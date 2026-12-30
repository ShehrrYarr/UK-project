<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The logins shown on the demo page. Anyone can use them, so nobody may change them:
 * one visitor would lock out the next.
 */
final class DemoLogins
{
    public const PASSWORD = 'password';

    /** Role on the page => email and till PIN. DemoSeeder and its companions create them. */
    public const ALL = [
        'owner' => ['email' => 'owner@burgercraft.co.uk', 'pin' => null],
        'manager' => ['email' => 'camden.admin@burgercraft.co.uk', 'pin' => '9001'],
        'cashier' => ['email' => 'camden.cashier@burgercraft.co.uk', 'pin' => '1001'],
        'manager-manchester' => ['email' => 'manchester.admin@burgercraft.co.uk', 'pin' => '9002'],
        'cashier-manchester' => ['email' => 'manchester.cashier@burgercraft.co.uk', 'pin' => '1002'],
        'kitchen' => ['email' => 'camden.kitchen@burgercraft.co.uk', 'pin' => null],
        'driver' => ['email' => 'camden.driver@burgercraft.co.uk', 'pin' => null],
        'staff' => ['email' => 'camden.staff@burgercraft.co.uk', 'pin' => null],
        'customer' => ['email' => 'mia@example.com', 'pin' => null],
    ];

    /** The demo brand, once it is set up and switched on. */
    public static function tenant(): ?Tenant
    {
        return Tenant::where('is_demo', true)->where('is_active', true)->first();
    }

    /** Call it inside the demo brand's context. */
    public static function find(string $role): User|Customer|null
    {
        $email = self::ALL[$role]['email'];

        return $role === 'customer' ? Customer::firstWhere('email', $email) : User::where('email', $email)->where('is_active', true)->first();
    }

    public static function isLocked(Model $person): bool
    {
        return $person->exists && self::isDemo($person->tenant_id)
            && in_array($person->getOriginal('email'), array_column(self::ALL, 'email'), true);
    }

    /** Refuses a change to what someone logs in with. Everything else about the person can be tried out. */
    public static function protect(User $person): void
    {
        $changed = $person->isDirty(['email', 'role', 'is_active', 'pin_code'])
            || ($person->isDirty('password') && ! Hash::check(self::PASSWORD, $person->password)); // the same password may be hashed again
        if ($changed && self::isLocked($person)) {
            throw ValidationException::withMessages(['form.email' => 'Visitors share this demo login, so its email, password, PIN, role and status stay as they are. Add a new staff member to try this.']);
        }
    }

    private static function isDemo(?int $tenantId): bool
    {
        $current = app(TenantContext::class)->tenant();

        return $current?->id === $tenantId ? (bool) $current?->is_demo : Tenant::whereKey($tenantId)->where('is_demo', true)->exists();
    }
}
