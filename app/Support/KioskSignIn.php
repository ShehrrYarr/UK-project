<?php

namespace App\Support;

use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets a customer use their account at a kiosk without typing a password there. The kiosk shows a QR code, the customer
 * opens it on their own phone, logs in on the brand's website and confirms.
 *
 * The kiosk keeps a token for this one visit. The code in the QR code is a different one, so whoever photographs the
 * screen learns nothing about the customer.
 */
final class KioskSignIn
{
    /** To scan the code. */
    private const SCAN = 3;

    /** To log in or create an account, once the page is open. */
    private const LOG_IN = 10;

    /** To finish the order. */
    private const VISIT = 30;

    /** @return array{token: string, code: string, number: string} */
    public static function start(Device $device): array
    {
        [$token, $code, $number] = [Str::random(48), Str::random(32), (string) random_int(100, 999)];
        $ends = now()->addMinutes(self::SCAN);
        self::write($token, ['tenant' => $device->tenant_id, 'device' => $device->id, 'shop' => $device->shop->name, 'number' => $number, 'code' => $code, 'state' => 'waiting', 'customer' => null], $ends);
        Cache::put(self::codeKey($code), $token, $ends);

        return compact('token', 'code', 'number');
    }

    /** What the kiosk asks for while its QR code is on the screen: waiting, opened, signed_in or ended. */
    public static function state(Device $device, string $token): string
    {
        return self::visit($device, $token)['state'] ?? 'ended';
    }

    /** Whose order this is. The kiosk sends the token with every price and order. */
    public static function customer(Device $device, string $token): Customer
    {
        $visit = self::visit($device, $token);

        return ($visit && $visit['customer'] ? Customer::find($visit['customer']) : null)
            ?? throw new PosException('You are signed out at this kiosk. Scan the code again to use your points.', 'customer_gone', 409);
    }

    public static function end(Device $device, string $token): void
    {
        if ($visit = self::visit($device, $token)) {
            Cache::forget(self::codeKey($visit['code']));
            Cache::forget(self::key($token));
        }
    }

    /**
     * The page behind the QR code. Opening it gives the customer time to log in.
     *
     * @return array{shop: string, number: string, state: string}|null null when the code has run out or was used
     */
    public static function open(int $tenantId, string $code): ?array
    {
        [$token, $visit] = self::byCode($tenantId, $code);
        if ($visit === null) {
            return null;
        }
        if ($visit['state'] === 'waiting') {
            $ends = now()->addMinutes(self::LOG_IN);
            self::write($token, $visit = ['state' => 'opened'] + $visit, $ends);
            Cache::put(self::codeKey($code), $token, $ends);
        }

        return $visit;
    }

    /** The customer said yes on their phone. A code works once. */
    public static function confirm(int $tenantId, string $code, Customer $customer): bool
    {
        [$token, $visit] = self::byCode($tenantId, $code);
        if ($visit === null || Cache::pull(self::codeKey($code)) === null) {
            return false;
        }
        self::write($token, ['state' => 'signed_in', 'customer' => $customer->id] + $visit, now()->addMinutes(self::VISIT));

        return true;
    }

    private static function visit(Device $device, string $token): ?array
    {
        $visit = Cache::get(self::key($token));

        return $visit && $visit['device'] === $device->id ? $visit : null;
    }

    /** @return array{?string, ?array<string, mixed>} */
    private static function byCode(int $tenantId, string $code): array
    {
        $token = Cache::get(self::codeKey($code));
        $visit = $token ? Cache::get(self::key($token)) : null;

        return $visit && $visit['tenant'] === $tenantId ? [$token, $visit] : [null, null];
    }

    private static function write(string $token, array $visit, \DateTimeInterface $ends): void
    {
        Cache::put(self::key($token), $visit, $ends);
    }

    private static function key(string $token): string
    {
        return 'kiosk-visit:'.hash('sha256', $token);
    }

    private static function codeKey(string $code): string
    {
        return "kiosk-code:{$code}";
    }
}
