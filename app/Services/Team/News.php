<?php

namespace App\Services\Team;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Announcement;
use App\Models\Shop;
use App\Models\StaffNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Announcements. A Shop Admin writes for their own branches, a Super Admin also for all of them at once. */
class News
{
    public function __construct(private TeamAccess $access) {}

    public function write(User $by, ?Shop $shop, string $title, string $body): Announcement
    {
        if ($shop === null && $by->role !== UserRole::SuperAdmin) {
            throw new PosException('Only a Super Admin can write to all branches.', 'needs_super_admin', 403);
        }
        $row = Announcement::create(['shop_id' => $shop?->id, 'user_id' => $by->id, 'title' => $title, 'body' => $body]);
        StaffNotice::send(array_diff($this->readers($row)->pluck('id')->all(), [$by->id]), 'announcement', $title, mb_strimwidth($body, 0, 160, '...'), ['screen' => 'announcement', 'id' => $row->id]);

        return $row;
    }

    public function change(Announcement $row, string $title, string $body): Announcement
    {
        $row->update(['title' => $title, 'body' => $body]);

        return $row;
    }

    /** @return Builder<Announcement> those this manager may change, newest first */
    public function mine(User $manager): Builder
    {
        return Announcement::with(['shop', 'user'])->withCount(['reads as readers', 'reads as read_count' => fn (Builder $query) => $query->where('user_id', $manager->id)])
            ->when($manager->role !== UserRole::SuperAdmin, fn (Builder $query) => $query->whereIn('shop_id', $manager->accessibleShops()->modelKeys()))->latest('id');
    }

    public function find(User $manager, int $id): Announcement
    {
        return $this->mine($manager)->find($id) ?? throw new PosException('This announcement is not there any more.', 'not_found', 404);
    }

    /**
     * How many people each one is for, by its id.
     *
     * @param  Collection<int, Announcement>  $rows
     * @return array<int, int>
     */
    public function audience(Collection $rows): array
    {
        $counts = [];

        return $rows->mapWithKeys(function (Announcement $row) use (&$counts) {
            $counts[$row->shop_id ?? 0] ??= $this->readers($row)->count();

            return [$row->id => $counts[$row->shop_id ?? 0]];
        })->all();
    }

    /** @return Builder<User> */
    private function readers(Announcement $row): Builder
    {
        return User::where('is_active', true)->where('role', '!=', UserRole::SuperAdmin)
            ->whereHas('shops', fn (Builder $query) => $query->when($row->shop_id, fn (Builder $q) => $q->whereKey($row->shop_id)));
    }
}
