<?php

namespace App\Auth;

use App\Tenancy\TenantContext;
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
        $key = implode('|', ['login', $guard, $this->context->tenantId() ?? 0, Str::lower($email), request()->ip()]);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        // Same message for a wrong password, unknown email or deactivated account.
        if (! Auth::guard($guard)->attempt(['email' => $email, 'password' => $password] + $also, $remember)) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($key);
        session()->regenerate();
    }
}
