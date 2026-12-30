<?php

namespace App\Services\Team;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Attendance;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSite;
use App\Models\StaffNotice;
use App\Models\StaffPhone;
use App\Models\User;
use App\Support\Distance;
use App\Support\TeamJson;
use App\Support\Week;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Clocking in and out on one's own phone. The time is always the server's. A bad location never stops anybody;
 * it only means that a manager has to look at it.
 */
class TimeClock
{
    /** After this many hours the system stops counting. */
    public const MAX_HOURS = 14;

    private const REMIND_HOURS = 10;

    /** Phones are often less exact than this indoors, and a phone could claim any number. */
    private const MOST_INACCURACY = 100;

    public function __construct(private Roster $roster, private Timesheets $timesheets, private TenantContext $context) {}

    public function current(User $user): ?Attendance
    {
        return Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->where('user_id', $user->id)->atWork()->latest('clock_in')->first();
    }

    /** @param  array<string, mixed>  $data  code, method, request_id, latitude, longitude, accuracy, mocked */
    public function in(User $user, string $phone, array $data): Attendance
    {
        return $this->once($user, 'in_request', $data['request_id'], function () use ($user, $phone, $data) {
            $site = $this->siteFor($user, $data['code']);
            if ($current = $this->current($user)) {
                throw new PosException("You are already at work, since {$this->time($current->clock_in)}.", 'already_in', 409, ['current' => (new TeamJson)->attendance($current)]);
            }
            $now = CarbonImmutable::now()->startOfSecond();
            [$distance, $flags] = $this->whereabouts($site, $data);
            $attendance = new Attendance([
                'shop_id' => $site->shop_id, 'user_id' => $user->id, 'work_date' => Week::dateOf($now), 'clock_in' => $now, 'in_method' => $data['method'],
                'in_distance' => $distance, 'in_phone' => $phone, 'in_request' => $data['request_id'], 'planned_shift_id' => $this->roster->shiftFor($user->id, $site->shop_id, $now)?->id,
            ]);
            $attendance->addFlags([...$flags, ...$this->phoneFlags($user, $phone, $attendance->work_date->toDateString())]);
            $attendance->save();
            $this->roster->measure($attendance->planned_shift_id);

            return $attendance;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function out(User $user, string $phone, array $data): Attendance
    {
        return $this->once($user, 'out_request', $data['request_id'], function () use ($user, $phone, $data) {
            $site = $this->siteFor($user, $data['code']);
            $attendance = $this->mustBeAtWork($user);
            if ($attendance->shop_id !== $site->shop_id) {
                throw new PosException("You clocked in at {$attendance->shop->name}. Clock out there.", 'wrong_branch', 409);
            }
            [$distance, $flags] = $this->whereabouts($site, $data);
            $attendance->fill(['out_distance' => $distance, 'out_phone' => $phone, 'out_request' => $data['request_id']]);
            $attendance->addFlags([...$flags, ...$this->phoneFlags($user, $phone, $attendance->work_date->toDateString())]);
            $this->close($attendance, now(), $data['method']);

            return $attendance;
        });
    }

    public function startBreak(User $user, string $requestId): Attendance
    {
        return $this->onceForBreak($user, 'start_request', $requestId, function (Attendance $attendance) use ($requestId) {
            if ($attendance->currentBreak()) {
                throw new PosException('You are already on a break.', 'already_on_break', 409);
            }
            $attendance->breaks()->create(['shop_id' => $attendance->shop_id, 'started_at' => now(), 'start_request' => $requestId]);
        });
    }

    public function endBreak(User $user, string $requestId): Attendance
    {
        return $this->onceForBreak($user, 'end_request', $requestId, function (Attendance $attendance) use ($requestId) {
            $break = $attendance->currentBreak() ?? throw new PosException('You are not on a break.', 'not_on_break', 409);
            $break->update(['ended_at' => now(), 'end_request' => $requestId]);
        });
    }

    /** Closes what nobody closed, and reminds people a few hours before that. Runs for one brand. */
    public function tend(): void
    {
        $late = now()->subHours(self::MAX_HOURS);
        foreach (Attendance::atWork()->where('clock_in', '<=', $late)->pluck('user_id', 'id') as $id => $userId) {
            DB::transaction(function () use ($id, $userId, $late) {
                $this->lock($userId);
                $attendance = Attendance::with(['breaks', 'shop'])->atWork()->where('clock_in', '<=', $late)->find($id);
                if ($attendance === null) {
                    return; // clocked out in the meantime
                }
                $before = $this->timesheets->snapshot($attendance);
                $attendance->addFlags(['auto_closed']);
                $this->close($attendance, $attendance->clock_in->toImmutable()->addHours(self::MAX_HOURS), 'auto');
                $this->timesheets->record($attendance, null, 'auto_closed', $before);
                StaffNotice::send([$userId], 'forgot_out', 'You did not clock out', 'Send your manager the time you left on '.$attendance->work_date->format('l j F').'.', ['screen' => 'attendance', 'id' => $attendance->id, 'date' => $attendance->work_date->toDateString()]);
            });
        }

        $forgotten = Attendance::atWork()->whereNull('reminded_at')->where(fn ($query) => $query->where('clock_in', '<=', now()->subHours(self::REMIND_HOURS))
            ->orWhereHas('plannedShift', fn ($shift) => $shift->where('ends_at', '<=', now()->subMinutes(30))));
        foreach ($forgotten->get() as $attendance) {
            $attendance->update(['reminded_at' => now()]);
            StaffNotice::send([$attendance->user_id], 'still_in', 'Are you still at work?', "You clocked in at {$this->time($attendance->clock_in)}. Do not forget to clock out.", ['screen' => 'attendance', 'id' => $attendance->id, 'date' => $attendance->work_date->toDateString()]);
        }
    }

    private function close(Attendance $attendance, CarbonInterface $at, string $method): void
    {
        $at = $at->toImmutable()->startOfSecond();
        if ($break = $attendance->currentBreak()) {
            $break->update(['ended_at' => $at->max($break->started_at)]);
        }
        $worked = $attendance->workedMinutes($at);
        $attendance->fill(['break_minutes' => $attendance->breakMinutes($at), 'worked_minutes' => $worked, 'clock_out' => $at, 'out_method' => $method])->save();
        $this->roster->measure($attendance->planned_shift_id);
    }

    private function siteFor(User $user, string $code): AttendanceSite
    {
        if ($user->role === UserRole::SuperAdmin) {
            throw new PosException('A Super Admin does not clock in.', 'not_for_you', 403);
        }
        $site = AttendanceSite::with('shop')->firstWhere('code', $code);
        if ($site === null || $site->code !== $code || $site->shop === null || ! $site->shop->is_active) {
            throw new PosException('This code is not valid. Ask your manager for the current one.', 'unknown_code', 404);
        }
        if (! $user->canAccessShop($site->shop)) {
            throw new PosException("You do not work at {$site->shop->name}.", 'other_branch', 403);
        }

        return $site;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{?int, list<string>} metres from the branch, and what is wrong
     */
    private function whereabouts(AttendanceSite $site, array $data): array
    {
        if (($data['latitude'] ?? null) === null || ($data['longitude'] ?? null) === null) {
            return [null, ['no_location']];
        }
        $flags = ($data['mocked'] ?? false) ? ['fake_location'] : [];
        // The manager's pages say so when a branch has no position. That is not the employee's fault.
        if (($branch = $site->position()) === null) {
            return [null, $flags];
        }
        $metres = (int) round(Distance::miles(...$branch, ...[(float) $data['latitude'], (float) $data['longitude']]) * 1609.344);
        if ($metres - min(self::MOST_INACCURACY, max(0, (float) ($data['accuracy'] ?? 0))) > $site->radius) {
            $flags[] = 'outside';
        }

        return [$metres, $flags];
    }

    /** @return list<string> */
    private function phoneFlags(User $user, string $phone, string $date): array
    {
        if ($this->context->tenant()->is_demo) {
            return []; // everybody shares the demo's logins
        }
        $flags = StaffPhone::where('user_id', $user->id)->where('uuid', $phone)->exists() ? [] : ['other_phone'];
        $others = Attendance::where('user_id', '!=', $user->id)->where('work_date', $date)
            ->where(fn ($query) => $query->where('in_phone', $phone)->orWhere('out_phone', $phone))->get();
        foreach ($others as $other) {
            if ($other->approved_at === null && $other->rejected_at === null && ! in_array('shared_phone', $other->flags ?? [], true)) {
                $other->addFlags(['shared_phone']);
                $other->save();
            }
        }

        return $others->isEmpty() ? $flags : [...$flags, 'shared_phone'];
    }

    private function mustBeAtWork(User $user): Attendance
    {
        return $this->current($user) ?? throw new PosException('You are not clocked in.', 'not_in', 409);
    }

    /** The phone tries again with the same number after losing the connection, and gets the first answer. */
    private function once(User $user, string $column, string $requestId, Closure $do): Attendance
    {
        $attendance = DB::transaction(function () use ($user, $column, $requestId, $do) {
            $this->lock($user->id);

            return Attendance::where('user_id', $user->id)->firstWhere($column, $requestId) ?? $do();
        });

        return $attendance->fresh(['user', 'shop', 'breaks', 'plannedShift']);
    }

    private function onceForBreak(User $user, string $column, string $requestId, Closure $do): Attendance
    {
        $attendance = DB::transaction(function () use ($user, $column, $requestId, $do) {
            $this->lock($user->id);
            $done = AttendanceBreak::where($column, $requestId)->whereIn('attendance_id', Attendance::where('user_id', $user->id)->select('id'))->first();
            if ($done) {
                return Attendance::findOrFail($done->attendance_id);
            }
            $attendance = $this->mustBeAtWork($user);
            $do($attendance);

            return $attendance;
        });

        return $attendance->fresh(['user', 'shop', 'breaks', 'plannedShift']);
    }

    private function lock(int $userId): void
    {
        User::withTrashed()->lockForUpdate()->findOrFail($userId);
    }

    private function time(CarbonInterface $at): string
    {
        return local_time($at, 'H:i');
    }
}
