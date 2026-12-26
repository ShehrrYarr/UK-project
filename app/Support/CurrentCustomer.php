<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Facades\Auth;

/** The customer logged in to this brand's storefront. Staff logins are separate and unaffected. */
class CurrentCustomer
{
    private const KEY = 'customer-key';

    public function get(): ?Customer
    {
        $guard = Auth::guard('customer');
        /** @var ?Customer $customer */
        $customer = $guard->user();
        if (! $customer || session(self::KEY) === $this->key($customer)) {
            return $customer;
        }
        if ($guard->viaRemember()) {
            session([self::KEY => $this->key($customer)]);

            return $customer;
        }
        $guard->logoutCurrentDevice(); // the password was changed somewhere else

        return null;
    }

    public function login(Customer $customer, bool $remember): void
    {
        Auth::guard('customer')->login($customer, $remember);
        session()->regenerate();
        session([self::KEY => $this->key($customer)]);
    }

    public function logout(): void
    {
        Auth::guard('customer')->logoutCurrentDevice();
        session()->forget(self::KEY);
        session()->regenerate();
        session()->regenerateToken();
    }

    private function key(Customer $customer): string
    {
        return hash_hmac('sha256', $customer->id.'|'.$customer->password, (string) config('app.key'));
    }
}
