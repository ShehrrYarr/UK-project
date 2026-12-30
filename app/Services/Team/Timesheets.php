<?php

namespace App\Services\Team;

use App\Exceptions\PosException;
use App\Models\Attendance;
use App\Models\AttendanceChange;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\User;
use App\Support\Week;
use App\Tenancy\ShopScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Hours after they were worked: correcting, checking, adding up and approving them. Every change is written down. */
class Timesheets
{
    private const MAX_HOURS = 24;

    public function __construct(private TeamAccess $access, private Roster $roster) {}

    /** Somebody forgot to clock in and out for a whole shift. */
    public function enter(User $by, Shop $shop, User $person, CarbonImmutable $in, CarbonImmutable $out, int $break, string $reason): Attendance
    {
        $this->access->mustDecide($by, $person);

        return DB::transaction(function () use ($by, $shop, $person, $in, $out, $break, $reason) {
            User::withTrashed()->lockForUpdate()->findOrFail($person->id);
            $worked = $this->mustBePossible($person->id, $in, $out, $break);
            $attendance = Attendance::create([
                'shop_id' => $shop->id, 'user_id' => $person->id, 'work_date' => Week::dateOf($in), 'clock_in' => $in, 'clock_out' => $out, 'in_method' => 'manual', 'out_method' => 'manual',
                'break_minutes' => $break, 'worked_minutes' => $worked, 'is_changed' => true, 'planned_shift_id' => $this->roster->shiftFor($person->id, $shop->id, $in)?->id,
            ]);
            $this->roster->measure($attendance->planned_shift_id);
            $this->record($attendance, $by, 'created', null, $reason);

            return $attendance;
        });
    }

    /** Puts right a time and settles whatever had to be checked. Without an end only the start of somebody still at work changes. */
    public function correct(User $by, Attendance $attendance, CarbonImmutable $in, ?CarbonImmutable $out, int $break, string $reason): Attendance
    {
        return $this->change($by, $attendance, 'corrected', $reason, function (Attendance $attendance) use ($in, $out, $break) {
            $this->mustBeOpen($attendance);
            if ($out === null && $attendance->clock_out !== null) {
                throw new PosException('Enter when they left.', 'time_needed');
            }
            // Forms only know minutes. A time that stays the same keeps its seconds and how it was made.
            $same = fn ($old, $new) => $old && $new && $old->copy()->startOfMinute()->equalTo($new->startOfMinute());
            $in = $same($attendance->clock_in, $in) ? $attendance->clock_in->toImmutable() : $in;
            $out = $same($attendance->clock_out, $out) ? $attendance->clock_out->toImmutable() : $out;
            $worked = $this->mustBePossible($attendance->user_id, $in, $out, $break, $attendance);
            $wasShift = $attendance->planned_shift_id;
            if (! $attendance->clock_in->equalTo($in)) {
                $attendance->fill(['clock_in' => $in, 'in_method' => 'manual', 'work_date' => Week::dateOf($in), 'planned_shift_id' => $this->roster->shiftFor($attendance->user_id, $attendance->shop_id, $in)?->id]);
            }
            if ($out !== null) {
                // The single breaks only stay when they still add up.
                $fits = $attendance->breakMinutes($out) === $break && $attendance->breaks->every(fn ($row) => $row->started_at->gte($in) && $row->ended_at?->lte($out));
                if (! $fits) {
                    $attendance->breaks()->delete();
                }
                $attendance->fill(['clock_out' => $out, 'break_minutes' => $break, 'worked_minutes' => $worked]
                    + ($attendance->clock_out?->equalTo($out) ? [] : ['out_method' => 'manual']));
            }
            $attendance->fill(['is_changed' => true, 'needs_check' => false, 'rejected_at' => null, 'reject_reason' => null])->save();
            foreach (array_unique([$wasShift, $attendance->planned_shift_id]) as $shift) {
                $this->roster->measure($shift);
            }
        });
    }

    /** A manager looked at a flagged time. */
    public function check(User $by, Attendance $attendance, bool $accept, ?string $reason): Attendance
    {
        if (! $accept && trim((string) $reason) === '') {
            throw new PosException('Say why these hours do not count.', 'reason_needed');
        }

        return $this->change($by, $attendance, $accept ? 'accepted' : 'rejected', $reason, function (Attendance $attendance) use ($by, $accept, $reason) {
            $this->mustBeOpen($attendance);
            if ($accept && $attendance->needs_check && in_array('auto_closed', $attendance->flags ?? [], true)) {
                throw new PosException('They never clocked out. Enter the time they left.', 'time_needed');
            }
            if ($accept && $attendance->rejected_at) {
                $this->mustBePossible($attendance->user_id, $attendance->clock_in->toImmutable(), $attendance->clock_out?->toImmutable(), 0, $attendance);
            }
            $attendance->update(['needs_check' => false, 'rejected_at' => $accept ? null : now(), 'reject_reason' => $accept ? null : $reason]);
            $this->roster->measure($attendance->planned_shift_id);
            if (! $accept) {
                StaffNotice::send([$attendance->user_id], 'rejected', 'Hours were not accepted', $attendance->work_date->format('l j F').": {$reason} ({$by->name})", $this->target($attendance));
            }
        });
    }

    /**
     * Closes a week for payroll. Whoever has something to check, or is still at work, is left out.
     *
     * @param  list<int>|null  $userIds
     * @return array{int, list<array{id: int, name: string, message: string}>} people approved, and those left out
     */
    public function approve(User $by, Shop $shop, Week $week, ?array $userIds = null): array
    {
        return DB::transaction(function () use ($by, $shop, $week, $userIds) {
            $approved = 0;
            $skipped = [];
            $rows = $this->entries($shop, $week->from(), $week->to())->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))->lockForUpdate()->get();
            foreach ($rows->groupBy('user_id') as $mine) {
                $person = $mine->first()->user;
                $message = match (true) {
                    ! $this->access->canDecide($by, $person) => 'Only a Super Admin can approve these hours.',
                    $mine->contains(fn (Attendance $row) => $row->isAtWork()) => 'Still at work.',
                    $mine->contains(fn (Attendance $row) => $row->state() === 'to_check') => 'Something has to be checked first.',
                    default => null,
                };
                if ($message) {
                    $skipped[] = ['id' => $person->id, 'name' => $person->name, 'message' => $message];

                    continue;
                }
                $new = $mine->filter(fn (Attendance $row) => $row->rejected_at === null && $row->approved_at === null);
                foreach ($new as $row) {
                    $row->update(['approved_at' => now()]);
                    $this->record($row, $by, 'approved');
                }
                $approved += $new->isEmpty() ? 0 : 1;
            }

            return [$approved, $skipped];
        });
    }

    public function reopen(User $by, Shop $shop, Week $week, User $person): void
    {
        $this->access->mustDecide($by, $person);
        DB::transaction(function () use ($by, $shop, $week, $person) {
            foreach ($this->entries($shop, $week->from(), $week->to())->where('user_id', $person->id)->whereNotNull('approved_at')->lockForUpdate()->get() as $row) {
                $row->update(['approved_at' => null]);
                $this->record($row, $by, 'reopened');
            }
        });
    }

    /** @return Builder<Attendance> */
    public function entries(Shop $shop, string $from, string $to): Builder
    {
        return Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->where('shop_id', $shop->id)->whereBetween('work_date', [$from, $to])->orderBy('clock_in');
    }

    /**
     * A week of a branch, one row per person.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function week(User $viewer, Shop $shop, Week $week): Collection
    {
        $rows = $this->entries($shop, $week->from(), $week->to())->get()->groupBy('user_id');
        $shifts = $this->roster->inWeek($shop, $week)->published()->with(['user', 'attendances'])->get()->groupBy('user_id');
        $people = $this->access->staffOf($shop)->get()->keyBy('id');
        foreach ($rows->map->first()->union($shifts->map->first()) as $id => $record) {
            $people->has($id) || $people->put($id, $record->user); // has left since
        }
        $leave = $this->roster->leaveDays($people->keys(), $week->from(), $week->to());
        $grace = (int) ($this->roster->lateAfter([$shop->id])->first() ?? 5);

        return $people->sortBy('name')->map(function (User $person) use ($viewer, $rows, $shifts, $leave, $grace, $week) {
            $mine = $rows->get($person->id, collect());
            $counts = $mine->whereNull('rejected_at');
            $planned = $shifts->get($person->id, collect());

            return [
                'user' => $person,
                'days' => collect($week->days())->mapWithKeys(fn (string $day) => [$day => $counts->filter(fn (Attendance $row) => $row->work_date->toDateString() === $day)->sum->workedMinutes()])->all(),
                'leave' => collect($week->days())->filter(fn (string $day) => isset($leave["{$person->id}|{$day}"]))->mapWithKeys(fn (string $day) => [$day => $leave["{$person->id}|{$day}"]])->all(),
                'worked' => $counts->sum->workedMinutes(), 'breaks' => $counts->sum->breakMinutes(), 'planned' => $planned->sum(fn (PlannedShift $shift) => $shift->minutes()),
                'late' => $counts->where('late_minutes', '>', 0)->count(),
                'absent' => $planned->filter(fn (PlannedShift $shift) => $this->roster->status($shift, isset($leave["{$person->id}|{$shift->work_date->toDateString()}"]), $grace) === 'absent')->count(),
                'to_check' => $mine->filter(fn (Attendance $row) => $row->state() === 'to_check')->count(),
                'state' => match (true) {
                    $mine->contains(fn (Attendance $row) => $row->state() === 'to_check') => 'to_check',
                    $counts->isNotEmpty() && $counts->every(fn (Attendance $row) => $row->approved_at !== null) => 'approved',
                    default => 'open',
                },
                'can_decide' => $this->access->canDecide($viewer, $person),
            ];
        })->values();
    }

    public function record(Attendance $attendance, ?User $by, string $action, ?array $before = null, ?string $reason = null): void
    {
        AttendanceChange::create(['shop_id' => $attendance->shop_id, 'attendance_id' => $attendance->id, 'user_id' => $by?->id, 'action' => $action,
            'before' => $before, 'after' => $this->snapshot($attendance), 'reason' => $reason]);
    }

    /** @return array{clock_in: string, clock_out: ?string, break_minutes: int} */
    public function snapshot(Attendance $attendance): array
    {
        return ['clock_in' => $attendance->clock_in->toIso8601ZuluString(), 'clock_out' => $attendance->clock_out?->toIso8601ZuluString(), 'break_minutes' => $attendance->breakMinutes()];
    }

    /** Hours that were already approved have to be opened first. */
    public function mustBeOpen(Attendance $attendance): void
    {
        if ($attendance->approved_at !== null) {
            throw new PosException('These hours are already approved.', 'approved', 409);
        }
    }

    /** @return int the minutes worked */
    public function mustBePossible(int $userId, CarbonImmutable $in, ?CarbonImmutable $out, int $break, ?Attendance $except = null): int
    {
        $end = $out ?? CarbonImmutable::now();
        if ($end->isFuture() || $in->isFuture()) {
            throw new PosException('That time has not come yet.', 'in_future');
        }
        if ($end->lte($in)) {
            throw new PosException('They cannot leave before they came.', 'wrong_times');
        }
        $minutes = intdiv($end->getTimestamp() - $in->getTimestamp(), 60);
        if ($minutes > self::MAX_HOURS * 60) {
            throw new PosException('That is longer than '.self::MAX_HOURS.' hours.', 'too_long');
        }
        if ($break < 0 || $break > $minutes) {
            throw new PosException('The break is longer than the shift.', 'wrong_break');
        }
        $overlaps = Attendance::withoutGlobalScope(ShopScope::class)->counts()->where('user_id', $userId)->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->where('clock_in', '<', $end)->where(fn ($query) => $query->whereNull('clock_out')->orWhere('clock_out', '>', $in))->exists();
        if ($overlaps) {
            throw new PosException('There are already hours for that time.', 'overlaps', 409);
        }

        return $minutes - $break;
    }

    private function change(User $by, Attendance $attendance, string $action, ?string $reason, callable $do): Attendance
    {
        return DB::transaction(function () use ($by, $attendance, $action, $reason, $do) {
            User::withTrashed()->lockForUpdate()->findOrFail($attendance->user_id);
            $attendance = Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->findOrFail($attendance->id);
            $this->access->mustDecide($by, $attendance->user);
            $before = $this->snapshot($attendance);
            $do($attendance);
            $attendance = $attendance->fresh(['user', 'shop', 'breaks', 'plannedShift']);
            $this->record($attendance, $by, $action, $before, $reason);

            return $attendance;
        });
    }

    /** @return array<string, mixed> */
    private function target(Attendance $attendance): array
    {
        return ['screen' => 'attendance', 'id' => $attendance->id, 'date' => $attendance->work_date->toDateString()];
    }
}
