<?php

namespace App\Services\Team;

use App\Exceptions\PosException;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\LeaveRequest;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\StaffPhone;
use App\Models\User;
use App\Support\Week;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** What employees ask for and managers decide: other times, leave and a new phone. */
class StaffRequests
{
    public function __construct(private TeamAccess $access, private Timesheets $timesheets) {}

    /** For a time that is wrong, or for a day that is missing (then with a shop). */
    public function askForTime(User $user, ?Attendance $attendance, Shop $shop, CarbonImmutable $in, CarbonImmutable $out, int $break, string $reason): AttendanceCorrection
    {
        return DB::transaction(function () use ($user, $attendance, $shop, $in, $out, $break, $reason) {
            User::lockForUpdate()->findOrFail($user->id);
            if ($attendance) {
                $this->timesheets->mustBeOpen($attendance);
                if ($attendance->isAtWork()) {
                    throw new PosException('Clock out first. Then you can ask for another time.', 'already_in', 409);
                }
            }
            $waiting = AttendanceCorrection::waiting()->where('user_id', $user->id)->where('clock_in', '<', $out)->where('clock_out', '>', $in)->exists()
                || ($attendance && AttendanceCorrection::waiting()->where('attendance_id', $attendance->id)->exists());
            if ($waiting) {
                throw new PosException('You already asked about this time. Your manager has not decided yet.', 'already_waiting', 409);
            }
            $this->timesheets->mustBePossible($user->id, $in, $out, $break, $attendance);
            $request = AttendanceCorrection::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'attendance_id' => $attendance?->id,
                'before' => $attendance ? $this->timesheets->snapshot($attendance) : null, 'clock_in' => $in, 'clock_out' => $out, 'break_minutes' => $break, 'reason' => $reason]);
            $this->tellManagers($user, 'Another time was asked for', $user->name.', '.local_time($in, 'l j F'), $shop->id);

            return $request->refresh();
        });
    }

    public function decideTime(User $by, AttendanceCorrection $request, bool $approve, ?string $answer): void
    {
        $request->loadMissing('user', 'shop');
        $this->access->mustDecide($by, $request->user);
        DB::transaction(function () use ($by, $request, $approve, $answer) {
            AttendanceCorrection::lockForUpdate()->findOrFail($request->id)->mustBeWaiting();
            if ($approve) {
                $times = [$request->clock_in->toImmutable(), $request->clock_out->toImmutable(), $request->break_minutes, $request->reason];
                $attendance = $request->attendance_id ? Attendance::findOrFail($request->attendance_id) : null;
                $attendance ? $this->timesheets->correct($by, $attendance, ...$times)
                    : $request->update(['attendance_id' => $this->timesheets->enter($by, $request->shop, $request->user, ...$times)->id]);
            }
            $request->decide($by, $approve, $answer);
            $this->answer($request->user_id, 'correction', $approve ? 'Your time was corrected' : 'Your time was not changed', local_time($request->clock_in, 'l j F'), $answer, ['screen' => 'corrections', 'id' => $request->id]);
        });
    }

    public function askForLeave(User $user, string $type, string $from, string $to, ?string $note): LeaveRequest
    {
        return DB::transaction(function () use ($user, $type, $from, $to, $note) {
            User::lockForUpdate()->findOrFail($user->id);
            if (LeaveRequest::where('user_id', $user->id)->where('state', '!=', LeaveRequest::REJECTED)->touching($from, $to)->exists()) {
                throw new PosException('You already asked for leave on one of these days.', 'overlaps', 409);
            }
            $request = LeaveRequest::create(['user_id' => $user->id, 'type' => $type, 'from_date' => $from, 'to_date' => $to, 'note' => $note])->refresh();
            $this->tellManagers($user, 'Leave was asked for', "{$user->name}, {$this->dates($request)}");

            return $request;
        });
    }

    /** Leave that was approved can still be called off. */
    public function decideLeave(User $by, LeaveRequest $request, bool $approve, ?string $answer): void
    {
        $request->loadMissing('user');
        $this->access->mustDecide($by, $request->user);
        DB::transaction(function () use ($by, $request, $approve, $answer) {
            $now = LeaveRequest::lockForUpdate()->findOrFail($request->id);
            $isCalledOff = ! $approve && $now->state === LeaveRequest::APPROVED;
            $isCalledOff || $now->mustBeWaiting();
            $request->decide($by, $approve, $answer);
            $this->answer($request->user_id, 'leave', match (true) {
                $approve => 'Your leave is approved',
                $isCalledOff => 'Your leave was called off',
                default => 'Your leave was not approved',
            }, $this->dates($request), $answer, ['screen' => 'leave', 'id' => $request->id]);
        });
    }

    public function decidePhone(User $by, User $person, bool $approve): void
    {
        $this->access->mustDecide($by, $person);
        DB::transaction(function () use ($person, $approve) {
            $phone = StaffPhone::where('user_id', $person->id)->lockForUpdate()->first();
            if ($phone?->waiting_uuid === null) {
                throw new PosException('No phone is waiting any more.', 'decided', 409);
            }
            $approve ? $phone->allowWaiting() : $phone->refuseWaiting();
        });
    }

    public function forgetPhone(User $by, User $person): void
    {
        $this->access->mustDecide($by, $person);
        StaffPhone::where('user_id', $person->id)->first()?->forget();
    }

    /**
     * Everything that waits for a decision at these branches.
     *
     * @param  Collection<int, Shop>  $shops
     * @return array{corrections: Collection, leave: Collection, phones: Collection}
     */
    public function waiting(Collection $shops): array
    {
        $ids = $this->access->staffIds($shops);

        return [
            'corrections' => AttendanceCorrection::with(['user', 'shop', 'decider'])->waiting()->whereIn('shop_id', $shops->modelKeys())->oldest('id')->get(),
            'leave' => LeaveRequest::with(['user', 'decider'])->waiting()->whereIn('user_id', $ids)->oldest('id')->get(),
            'phones' => StaffPhone::with('user')->whereNotNull('waiting_uuid')->whereIn('user_id', $ids)->oldest('waiting_since')->get(),
        ];
    }

    public function dates(LeaveRequest $request): string
    {
        $from = $request->from_date->format('j F');

        return $request->from_date->equalTo($request->to_date) ? $from : $from.' to '.$request->to_date->format('j F');
    }

    private function tellManagers(User $person, string $title, string $body, ?int $shopId = null): void
    {
        StaffNotice::send($this->access->decidersFor($person, $shopId), 'request', $title, $body, ['screen' => 'requests']);
    }

    private function answer(int $userId, string $type, string $title, string $body, ?string $answer, array $target): void
    {
        StaffNotice::send([$userId], $type, $title, $body.($answer ? ": {$answer}" : ''), $target + ['date' => Week::today()]);
    }
}
