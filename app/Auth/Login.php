<?php

namespace App\Auth;

use App\Models\Customer;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Login
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private TenantContext $context) {}

    /**
     * @param  array<string, mixed>  $also  what else must be true of the account
     *
     * @throws ValidationException
     */
    public function attempt(string $guard, string $email, string $password, bool $remember, array $also = ['is_active' => true]): void
    {
        $credentials = ['email' => $email, 'password' => $password] + $also;
        $this->limited($guard, $email, fn () => Auth::guard($guard)->attempt($credentials, $remember));
        session()->regenerate();
    }

    /**
     * Checks a password for an app, which has no session. The brand must be set.
     *
     * @param  array<string, mixed>  $also  what else must be true of the account
     *
     * @throws ValidationException
     */
    public function check(string $email, string $password, string $guard = 'web', array $also = ['is_active' => true]): User|Customer
    {
        $login = Auth::guard($guard);
        $this->limited($guard, $email, fn () => $login->validate(['email' => $email, 'password' => $password] + $also));

        return $login->getLastAttempted();
    }

    /** @param  Closure(): bool  $try */
    private function limited(string $guard, string $email, Closure $try): void
    {
        $key = implode('|', ['login', $guard, $this->context->tenantId() ?? 0, Str::lower($email), request()->ip()]);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        // Same message for a wrong password, unknown email or deactivated account.
        if (! $try()) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($key);
    }
}
