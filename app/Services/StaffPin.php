<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Checks till PINs. A 4-digit PIN is only safe with a strict limit on guesses. */
class StaffPin
{
    private const TRIES = 5;

    private const LOCK_SECONDS = 300;

    public const POS_ROLES = [UserRole::SuperAdmin, UserRole::ShopAdmin, UserRole::Cashier];

    public const MANAGER_ROLES = [UserRole::SuperAdmin, UserRole::ShopAdmin];

    /** @param  list<UserRole>  $roles */
    public function check(Shop $shop, int $userId, string $pin, array $roles = self::POS_ROLES): User
    {
        $key = "pin:{$shop->tenant_id}:{$userId}";
        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            throw new PosException('Too many wrong PINs. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.', 'pin_locked', 429);
        }

        $user = User::find($userId);
        if (! $user || ! $user->is_active || ! in_array($user->role, $roles, true) || ! $user->canAccessShop($shop)
            || $user->pin_code === null || ! Hash::check($pin, $user->pin_code)) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            throw new PosException('Wrong PIN.', 'pin_wrong');
        }
        RateLimiter::clear($key);

        return $user;
    }
}
