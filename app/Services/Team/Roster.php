<?php

namespace App\Services\Team;

use App\Exceptions\PosException;
use App\Models\Attendance;
use App\Models\AttendanceSite;
use App\Models\LeaveRequest;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\User;
use App\Support\Week;
use App\Tenancy\ShopScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The weekly plan, and what it says about being late or missing. */
class Roster
{
    private const MAX_HOURS = 16;

    public function __construct(private TeamAccess $access) {}

    /** @param  array{user_id: int, date: string, start: string, end: string, note?: ?string}  $data */
    public function save(Shop $shop, array $data, ?PlannedShift $shift = null): PlannedShift
    {
        $person = $this->access->personAt($shop, (int) $data['user_id']);
        [$starts, $ends] = $this->times($data['date'], $data['start'], $data['end']);

        return DB::transaction(function () use ($shop, $data, $shift, $person, $starts, $ends) {
            User::lockForUpdate()->findOrFail($person->id);
            $this->mustFit($shop, $person, $data['date'], $starts, $ends, $shift?->id);
            $before = $shift?->user_id;
            $shift ??= new PlannedShift(['shop_id' => $shop->id]);
            $shift->fill(['user_id' => $person->id, 'work_date' => $data['date'], 'starts_at' => $starts, 'ends_at' => $ends, 'note' => ($data['note'] ?? '') ?: null]);
            $isChanged = $shift->exists && $shift->isDirty();
            $shift->save();
            if ($isChanged) {
                // Hours that were already worked on it belong to whoever worked them.
                if ($before !== $person->id) {
                    Attendance::where('planned_shift_id', $shift->id)->update(['planned_shift_id' => null, 'late_minutes' => 0, 'early_minutes' => 0]);
                }
                $this->measure($shift->id);
                if ($shift->published_at) {
                    $this->tell($person->id, 'Your shift has changed', $shift);
                    if ($before !== $person->id) {
                        $this->tell($before, 'A shift was taken off your plan', $shift);
                    }
                }
            }

            return $shift;
        });
    }

    public function delete(PlannedShift $shift): void
    {
        DB::transaction(function () use ($shift) {
            Attendance::where('planned_shift_id', $shift->id)->update(['planned_shift_id' => null, 'late_minutes' => 0, 'early_minutes' => 0]);
            $shift->delete();
            if ($shift->published_at && $shift->ends_at->isFuture()) {
                $this->tell($shift->user_id, 'A shift was taken off your plan', $shift);
            }
        });
    }

    /** Employees see the week from now on. */
    public function publish(Shop $shop, Week $week): int
    {
        return DB::transaction(function () use ($shop, $week) {
            $new = $this->inWeek($shop, $week)->whereNull('published_at')->lockForUpdate()->get();
            PlannedShift::whereKey($new->modelKeys())->update(['published_at' => now()]);
            StaffNotice::send($new->pluck('user_id'), 'plan', 'Your work plan is ready', "{$shop->name}, {$week->label()}", ['screen' => 'shifts', 'date' => $week->from()]);

            return $new->count();
        });
    }

    /**
     * Copies a week's shifts as a draft.
     *
     * @return array{int, list<array{name: string, date: string, message: string}>} how many, and what did not fit
     */
    public function copy(Shop $shop, Week $from, Week $to): array
    {
        $days = array_combine($from->days(), $to->days());
        $copied = 0;
        $skipped = [];
        foreach ($this->inWeek($shop, $from)->with('user')->orderBy('starts_at')->get() as $shift) {
            $date = $days[$shift->work_date->toDateString()];
            try {
                $this->save($shop, ['user_id' => $shift->user_id, 'date' => $date, 'start' => local_time($shift->starts_at, 'H:i'), 'end' => local_time($shift->ends_at, 'H:i'), 'note' => $shift->note]);
                $copied++;
            } catch (PosException $e) {
                $skipped[] = ['name' => $shift->user->name, 'date' => $date, 'message' => $e->getMessage()];
            }
        }

        return [$copied, $skipped];
    }

    /** The published shift somebody is clocking in for. A running one, unless the next begins within half an hour. */
    public function shiftFor(int $userId, int $shopId, CarbonImmutable $at): ?PlannedShift
    {
        $near = PlannedShift::published()->where('user_id', $userId)->where('shop_id', $shopId)
            ->where('ends_at', '>', $at)->where('starts_at', '<=', $at->addHours(4))->orderBy('starts_at')->get();

        return $near->first(fn (PlannedShift $shift) => $shift->starts_at->between($at, $at->addMinutes(30))) ?? $near->first();
    }

    /** Works out again who was late for a shift and who left early. Coming back after a pause is neither. */
    public function measure(?int $shiftId): void
    {
        $shift = $shiftId ? PlannedShift::with(['attendances' => fn ($query) => $query->counts()->orderBy('clock_in')])->find($shiftId) : null;
        if ($shift === null) {
            return;
        }
        $grace = (int) (AttendanceSite::where('shop_id', $shift->shop_id)->value('late_after') ?? 5);
        $over = fn (int $seconds) => $seconds > $grace * 60 ? intdiv($seconds, 60) : 0;
        foreach ($shift->attendances as $i => $attendance) {
            $isLast = $i === $shift->attendances->count() - 1;
            $attendance->update([
                'late_minutes' => $i === 0 ? $over($attendance->clock_in->getTimestamp() - $shift->starts_at->getTimestamp()) : 0,
                'early_minutes' => $isLast && $attendance->clock_out ? $over($shift->ends_at->getTimestamp() - $attendance->clock_out->getTimestamp()) : 0,
            ]);
        }
    }

    /** coming, working, late, done, absent or leave. Needs the shift's attendances. */
    public function status(PlannedShift $shift, bool $isOnLeave, int $lateAfter = 5): string
    {
        $worked = $shift->attendances->whereNull('rejected_at');

        return match (true) {
            $worked->contains(fn (Attendance $attendance) => $attendance->isAtWork()) => 'working',
            $worked->isNotEmpty() => 'done',
            $isOnLeave => 'leave',
            now()->lte($shift->starts_at->copy()->addMinutes($lateAfter)) => 'coming',
            now()->lt($shift->ends_at) => 'late',
            default => 'absent',
        };
    }

    /**
     * @param  Collection<int, int>|list<int>  $shopIds
     * @return Collection<int, int> minutes by shop
     */
    public function lateAfter(Collection|array $shopIds): Collection
    {
        return AttendanceSite::whereIn('shop_id', $shopIds)->pluck('late_after', 'shop_id');
    }

    /**
     * Approved leave as "user|date" => type.
     *
     * @param  iterable<int>|null  $userIds
     * @return array<string, string>
     */
    public function leaveDays(?iterable $userIds, string $from, string $to): array
    {
        $days = [];
        $query = LeaveRequest::where('state', LeaveRequest::APPROVED)->touching($from, $to)->when($userIds !== null, fn ($q) => $q->whereIn('user_id', [...$userIds]));
        foreach ($query->get() as $leave) {
            for ($day = $leave->from_date->toImmutable(); $day->lte($leave->to_date); $day = $day->addDay()) {
                if (($date = $day->toDateString()) >= $from && $date <= $to) {
                    $days["{$leave->user_id}|{$date}"] = $leave->type;
                }
            }
        }

        return $days;
    }

    public function inWeek(Shop $shop, Week $week)
    {
        return PlannedShift::where('shop_id', $shop->id)->whereBetween('work_date', [$week->from(), $week->to()]);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function times(string $date, string $start, string $end): array
    {
        $starts = Week::moment("{$date} {$start}");
        $ends = Week::moment("{$date} {$end}");
        if ($ends->lte($starts)) {
            $ends = Week::moment(CarbonImmutable::parse($date)->addDay()->toDateString()." {$end}");
        }
        if ($starts->diffInHours($ends) > self::MAX_HOURS) {
            throw new PosException('A shift can be at most '.self::MAX_HOURS.' hours long.', 'too_long');
        }

        return [$starts, $ends];
    }

    private function mustFit(Shop $shop, User $person, string $date, CarbonImmutable $starts, CarbonImmutable $ends, ?int $except): void
    {
        // Also at the brand's other branches.
        $other = PlannedShift::withoutGlobalScope(ShopScope::class)->with('shop')->where('user_id', $person->id)->when($except, fn ($q) => $q->whereKeyNot($except))
            ->where('starts_at', '<', $ends)->where('ends_at', '>', $starts)->first();
        if ($other) {
            $when = local_time($other->starts_at, 'H:i').' to '.local_time($other->ends_at, 'H:i');
            throw $other->shop_id === $shop->id
                ? new PosException("{$person->name} already has a shift from {$when}.", 'overlaps', 409)
                : new PosException("{$person->name} works at {$other->shop->name} from {$when}.", 'works_elsewhere', 409);
        }
        if ($this->leaveDays([$person->id], $date, $date) !== []) {
            throw new PosException("{$person->name} is on leave that day.", 'on_leave', 409);
        }
    }

    private function tell(int $userId, string $title, PlannedShift $shift): void
    {
        StaffNotice::send([$userId], 'plan', $title, local_time($shift->starts_at, 'l j F, H:i').' to '.local_time($shift->ends_at, 'H:i'),
            ['screen' => 'shifts', 'date' => $shift->work_date->toDateString()]);
    }
}
