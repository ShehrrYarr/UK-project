<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Checks till PINs. A 4-digit PIN is only safe with a strict limit on guesses. */
class StaffPin
{
    private const TRIES = 5;

    private const LOCK_SECONDS = 300;

    /** A till that guessed wrong too often waits a minute, and longer when it keeps happening. */
    private const TILL_LOCK_SECONDS = 60;

    private const TILL_LONG_LOCK_SECONDS = 900;

    private const LOCKS_BEFORE_LONG = 3;

    public const POS_ROLES = [UserRole::SuperAdmin, UserRole::ShopAdmin, UserRole::Cashier];

    public const MANAGER_ROLES = [UserRole::SuperAdmin, UserRole::ShopAdmin];

    /** @return Builder<User> everyone who can use a till of this shop */
    public static function peopleAt(Shop $shop): Builder
    {
        return User::where('is_active', true)->whereNotNull('pin_code')
            ->where(fn (Builder $query) => $query->where('role', UserRole::SuperAdmin)
                ->orWhere(fn (Builder $query) => $query->whereIn('role', self::POS_ROLES)->whereHas('shops', fn (Builder $q) => $q->whereKey($shop->id))));
    }

    /** Checks the PIN of a person who was chosen first: the kiosk's staff menu, and POS 1.0. @param  list<UserRole>  $roles */
    public function check(Shop $shop, int $userId, string $pin, array $roles = self::POS_ROLES): User
    {
        $key = "pin:{$shop->tenant_id}:{$userId}";
        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            throw $this->locked($key);
        }

        $user = User::find($userId);
        if (! $user || ! $user->is_active || ! in_array($user->role, $roles, true) || ! $user->canAccessShop($shop)
            || $user->pin_code === null || ! Hash::check($pin, $user->pin_code)) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            throw new PosException('Wrong PIN.', 'pin_wrong');
        }
        RateLimiter::clear($key);
        $this->learn($shop->tenant_id, $pin);

        return $user;
    }

    /**
     * Finds the person at this shop by PIN alone.
     *
     * @param  string  $where  the till or login that wrong tries are counted for
     */
    public function identify(Shop $shop, string $pin, string $where): User
    {
        $key = "pin-at:{$shop->tenant_id}:{$where}";
        if (RateLimiter::tooManyAttempts("{$key}:locked", 1)) {
            throw $this->locked("{$key}:locked");
        }

        $this->learn($shop->tenant_id, $pin);
        $people = self::peopleAt($shop)->where('pin_lookup', User::pinLookup($shop->tenant_id, $pin))->limit(2)->get();
        if ($people->count() === 1) {
            RateLimiter::clear($key);

            return $people->first();
        }
        if ($people->count() > 1) {
            throw new PosException('Two people here have this PIN. A manager can set a new one on the website.', 'pin_shared', 409);
        }

        if (RateLimiter::hit($key, self::LOCK_SECONDS) >= self::TRIES) {
            RateLimiter::clear($key);
            $locks = RateLimiter::hit("{$key}:locks", 3600);
            RateLimiter::hit("{$key}:locked", $locks < self::LOCKS_BEFORE_LONG ? self::TILL_LOCK_SECONDS : self::TILL_LONG_LOCK_SECONDS);
        }
        throw new PosException('Wrong PIN.', 'pin_wrong');
    }

    /**
     * Whether someone else who can use a till in one of these shops has the same PIN.
     *
     * @param  list<int>  $shopIds
     * @param  string|null  $pin  a new PIN, or null to keep the one the person has
     */
    public function isTaken(User $user, UserRole $role, array $shopIds, ?string $pin, int $tenantId): bool
    {
        if (! in_array($role, self::POS_ROLES, true)) {
            return false;
        }
        if ($pin !== null) {
            $this->learn($tenantId, $pin);
        }
        $lookup = $pin === null ? $user->pin_lookup : User::pinLookup($tenantId, $pin);

        return $lookup !== null && User::where('is_active', true)->whereIn('role', self::POS_ROLES)->where('pin_lookup', $lookup)->whereKeyNot($user->id ?? 0)
            ->when($role !== UserRole::SuperAdmin, fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('role', UserRole::SuperAdmin)
                ->orWhereHas('shops', fn (Builder $q) => $q->whereKey($shopIds))))
            ->exists();
    }

    /**
     * PINs from before cannot be found by the PIN alone. The first time one is typed, everyone in the brand who has it
     * is marked, so once a PIN can be found, nobody else is left who has it too.
     */
    private function learn(int $tenantId, string $pin): void
    {
        $lookup = User::pinLookup($tenantId, $pin);
        if (User::withTrashed()->where('pin_lookup', $lookup)->exists()) {
            return;
        }
        $same = User::withTrashed()->whereNotNull('pin_code')->whereNull('pin_lookup')->get()->filter(fn (User $user) => Hash::check($pin, $user->pin_code));
        if ($same->isNotEmpty()) {
            User::withTrashed()->whereKey($same->modelKeys())->toBase()->update(['pin_lookup' => $lookup]);
        }
    }

    private function locked(string $key): PosException
    {
        $minutes = (int) max(1, ceil(RateLimiter::availableIn($key) / 60));

        return new PosException('Too many wrong PINs. Try again in '.$minutes.($minutes === 1 ? ' minute.' : ' minutes.'), 'pin_locked', 429);
    }
}
