<?php

namespace App\Services\Team;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\PlannedShift;
use App\Models\Shop;
use App\Models\User;
use App\Support\Week;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Rows;

/** Who is at work right now, and what is waiting for a manager. */
class TeamOverview
{
    /** What a manager should see first comes first. */
    private const ORDER = ['late' => 0, 'absent' => 1, 'on_break' => 2, 'working' => 3, 'coming' => 4, 'finished' => 5, 'leave' => 6];

    public function __construct(private Roster $roster, private StaffRequests $requests) {}

    /**
     * Everybody who works at these branches today or is there now.
     *
     * @param  Collection<int, Shop>  $shops
     * @return Rows<int, Rows<int, array{user: User, status: string, attendance: ?Attendance, shift: ?PlannedShift}>> by shop
     */
    public function people(Collection $shops): Rows
    {
        $ids = $shops->modelKeys();
        $today = Week::today();
        $attendances = Attendance::with(['user', 'shop', 'breaks', 'plannedShift'])->whereIn('shop_id', $ids)->counts()
            ->where(fn (Builder $query) => $query->where('work_date', $today)->orWhereNull('clock_out'))->orderBy('clock_in')->get();
        $shifts = PlannedShift::published()->with(['user', 'shop', 'attendances'])->whereIn('shop_id', $ids)->where('work_date', $today)->orderBy('starts_at')->get();
        $leave = $this->roster->leaveDays(null, $today, $today);
        $grace = $this->roster->lateAfter($ids);

        return $shops->toBase()->keyBy('id')->map(function (Shop $shop) use ($attendances, $shifts, $leave, $grace, $today) {
            $mine = $attendances->where('shop_id', $shop->id)->groupBy('user_id');
            $plan = $shifts->where('shop_id', $shop->id)->groupBy('user_id');

            return $mine->map->first()->union($plan->map->first())->map(function ($record, int $userId) use ($shop, $mine, $plan, $leave, $grace, $today) {
                $shifts = $plan->get($userId, collect())->map(fn (PlannedShift $shift) => [$shift, $this->roster->status($shift, isset($leave["{$userId}|{$today}"]), $grace[$shop->id] ?? 5)]);
                $attendance = $mine->get($userId)?->first(fn (Attendance $row) => $row->isAtWork()) ?? $mine->get($userId)?->last();
                [$shift, $status] = $shifts->first(fn (array $row) => $row[1] === 'late') ?? $shifts->first(fn (array $row) => $row[1] === 'absent')
                    ?? $shifts->first(fn (array $row) => $row[1] === 'coming') ?? $shifts->last() ?? [null, 'finished'];
                if ($attendance?->isAtWork()) {
                    [$shift, $status] = [$attendance->plannedShift, $attendance->state()];
                }

                return ['user' => $record->user, 'status' => $status === 'done' ? 'finished' : $status, 'attendance' => $attendance, 'shift' => $shift];
            })->sortBy(fn (array $row) => [self::ORDER[$row['status']] ?? 9, $row['user']->name])->values();
        });
    }

    /**
     * @param  Collection<int, Shop>  $shops
     * @return Rows<int, array{shop: Shop, people: Rows, counts: array<string, int>}>
     */
    public function today(Collection $shops): Rows
    {
        $people = $this->people($shops);
        $toCheck = $this->toCheck($shops);
        $requests = $this->requestCounts($shops);

        return $shops->toBase()->map(fn (Shop $shop) => ['shop' => $shop, 'people' => $people[$shop->id], 'counts' => array_map(
            fn (string $status) => $people[$shop->id]->where('status', $status)->count(),
            ['working' => 'working', 'on_break' => 'on_break', 'late' => 'late', 'absent' => 'absent', 'coming' => 'coming'],
        ) + ['to_check' => (int) ($toCheck[$shop->id] ?? 0), 'requests' => $requests[$shop->id]]])->values();
    }

    /**
     * @param  Collection<int, Shop>  $shops
     * @return Rows<int, int> times that a manager has to look at, by shop
     */
    public function toCheck(Collection $shops): Rows
    {
        return Attendance::toCheck()->whereIn('shop_id', $shops->modelKeys())->groupBy('shop_id')->selectRaw('shop_id, count(*) as number')->toBase()->pluck('number', 'shop_id');
    }

    /** Requests of these branches together, each counted once. */
    public function requests(Collection $shops): int
    {
        return array_sum(array_map(count(...), $this->requests->waiting($shops)));
    }

    /** @return Builder<Announcement> what this person has not read yet, since they are here */
    public function unread(User $user, array $shopIds): Builder
    {
        return Announcement::forShops($shopIds)->where('user_id', '!=', $user->id)->where('created_at', '>=', $user->created_at)
            ->whereDoesntHave('reads', fn (Builder $reads) => $reads->where('user_id', $user->id));
    }

    /** @return array<int, int> by shop; somebody at two branches counts at both */
    private function requestCounts(Collection $shops): array
    {
        $waiting = $this->requests->waiting($shops);
        $shopsOf = User::with('shops:id')->whereKey($waiting['leave']->pluck('user_id')->merge($waiting['phones']->pluck('user_id')))->get()->mapWithKeys(fn (User $user) => [$user->id => $user->shops->modelKeys()]);
        $at = fn (int $shopId) => fn ($row) => in_array($shopId, $shopsOf[$row->user_id] ?? [], true);

        return $shops->mapWithKeys(fn (Shop $shop) => [$shop->id => $waiting['corrections']->where('shop_id', $shop->id)->count()
            + $waiting['leave']->filter($at($shop->id))->count() + $waiting['phones']->filter($at($shop->id))->count()])->all();
    }
}
