<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\Concerns\BelongsToPerson;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Each employee clocks in with one phone. Another one has to be allowed by a manager. */
class StaffPhone extends TenantModel
{
    use BelongsToPerson;

    protected function casts(): array
    {
        return ['since' => 'datetime', 'waiting_since' => 'datetime'];
    }

    /** Managers may sign in anywhere, and the demo's logins are shared by everybody. */
    public static function isTiedToOne(User $user): bool
    {
        return ! in_array($user->role, [UserRole::SuperAdmin, UserRole::ShopAdmin], true) && ! self::isDemo();
    }

    /** Someone with the right password signs in on this phone. */
    public static function claim(User $user, string $uuid, string $name): void
    {
        if ($user->role === UserRole::SuperAdmin) {
            return;
        }
        $refused = DB::transaction(function () use ($user, $uuid, $name) {
            User::lockForUpdate()->findOrFail($user->id);
            $phone = self::firstOrNew(['user_id' => $user->id]);
            if ($phone->uuid === $uuid) {
                return false;
            }
            if ($phone->uuid === null || self::isDemo()) {
                $phone->fill(['uuid' => $uuid, 'name' => $name, 'since' => now(), 'waiting_uuid' => null, 'waiting_name' => null, 'waiting_since' => null])->save();

                return false;
            }
            if (! self::isTiedToOne($user)) {
                return false;
            }
            $phone->fill(['waiting_uuid' => $uuid, 'waiting_name' => $name, 'waiting_since' => now()])->save();

            return true;
        });
        if ($refused) {
            throw new PosException('Your login belongs to another phone. Ask your manager to allow this one, then sign in again.', 'other_phone', 409);
        }
    }

    /** The waiting phone becomes theirs, and the old one is signed out. */
    public function allowWaiting(): void
    {
        $this->update(['uuid' => $this->waiting_uuid, 'name' => $this->waiting_name, 'since' => now(), 'waiting_uuid' => null, 'waiting_name' => null, 'waiting_since' => null]);
        Device::endTeamSignIns($this->user_id, except: $this->uuid);
    }

    public function refuseWaiting(): void
    {
        $this->update(['waiting_uuid' => null, 'waiting_name' => null, 'waiting_since' => null]);
    }

    /** The next phone they sign in on becomes theirs. */
    public function forget(): void
    {
        $this->update(['uuid' => null, 'name' => null, 'since' => null, 'waiting_uuid' => null, 'waiting_name' => null, 'waiting_since' => null]);
        Device::endTeamSignIns($this->user_id);
    }

    private static function isDemo(): bool
    {
        return (bool) app(TenantContext::class)->tenant()?->is_demo;
    }
}
