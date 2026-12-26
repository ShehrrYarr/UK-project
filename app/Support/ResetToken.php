<?php

namespace App\Support;

use App\Models\Customer;

/** A password reset link: valid for an hour, and only until the password changes. Nothing is stored. */
final class ResetToken
{
    public static function make(Customer $customer): string
    {
        $expires = now()->addHour()->getTimestamp();

        return "{$customer->id}-{$expires}-".self::sign($customer, $expires);
    }

    /** Only ever finds customers of the brand being visited. */
    public static function customer(string $token): ?Customer
    {
        [$id, $expires, $signature] = explode('-', $token) + ['', '', ''];
        $customer = ctype_digit($id) && ctype_digit($expires) && (int) $expires > now()->getTimestamp() ? Customer::find((int) $id) : null;

        return $customer && hash_equals(self::sign($customer, (int) $expires), $signature) ? $customer : null;
    }

    private static function sign(Customer $customer, int $expires): string
    {
        return hash_hmac('sha256', "reset|{$customer->tenant_id}|{$customer->id}|{$expires}|{$customer->password}", (string) config('app.key'));
    }
}
