<?php

namespace App\Services\Team;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Who may do what with attendance. The website and the staff app both ask here. */
class TeamAccess
{
    public function isManager(User $user): bool
    {
        return in_array($user->role, [UserRole::SuperAdmin, UserRole::ShopAdmin], true);
    }

    /** One of the branches this manager looks after. */
    public function shop(User $manager, int $id): Shop
    {
        return $this->isManager($manager) ? $manager->accessibleShops()->find($id) ?? $this->refuse() : $this->refuse();
    }

    /** Nobody decides about their own hours: a Shop Admin's belong to the Super Admin. */
    public function canDecide(User $manager, User $person): bool
    {
        return $manager->role === UserRole::SuperAdmin
            || ($manager->role === UserRole::ShopAdmin && ! in_array($person->role, [UserRole::SuperAdmin, UserRole::ShopAdmin], true));
    }

    public function mustDecide(User $manager, User $person): void
    {
        if (! $this->canDecide($manager, $person)) {
            throw new PosException('Only a Super Admin can decide this for a Shop Admin.', 'needs_super_admin', 403);
        }
    }

    /** Everybody who can clock in at a branch. */
    public function staffOf(Shop $shop): Builder
    {
        return User::where('is_active', true)->where('role', '!=', UserRole::SuperAdmin)->whereHas('shops', fn (Builder $query) => $query->whereKey($shop->id))->orderBy('name');
    }

    public function personAt(Shop $shop, int $userId): User
    {
        return $this->staffOf($shop)->find($userId) ?? throw new PosException('This person does not work at this branch.', 'other_branch', 422);
    }

    /** Somebody from one of the manager's branches, for what is not tied to a single one, such as leave. */
    public function personOf(User $manager, int $userId): User
    {
        $person = User::where('role', '!=', UserRole::SuperAdmin)->find($userId);
        if ($person === null || ! $this->isManager($manager)) {
            $this->refuse();
        }
        if ($manager->role !== UserRole::SuperAdmin && ! $person->shops()->whereKey($manager->accessibleShops()->modelKeys())->exists()) {
            $this->refuse();
        }

        return $person;
    }

    /** @return list<int> who hears about something that has to be decided about this person */
    public function decidersFor(User $person, ?int $shopId = null): array
    {
        $shops = $shopId ? [$shopId] : $person->shops()->pluck('shops.id')->all();
        $all = User::where('is_active', true)->whereKeyNot($person->id)->where(fn (Builder $query) => $query->where('role', UserRole::SuperAdmin)
            ->orWhere(fn (Builder $q) => $q->where('role', UserRole::ShopAdmin)->whereHas('shops', fn (Builder $s) => $s->whereKey($shops))))->get();

        return $all->filter(fn (User $manager) => $this->canDecide($manager, $person))->modelKeys();
    }

    /**
     * @param  Collection<int, Shop>  $shops
     * @return list<int>
     */
    public function staffIds(Collection $shops): array
    {
        return User::where('is_active', true)->where('role', '!=', UserRole::SuperAdmin)->whereHas('shops', fn (Builder $query) => $query->whereKey($shops->modelKeys()))->pluck('id')->all();
    }

    private function refuse(): never
    {
        throw new PosException('You have no access to this branch.', 'no_access', 403);
    }
}
