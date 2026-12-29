<?php

namespace App\Payments\Kiosk;

use App\Models\KioskOrder;
use App\Payments\PaymentFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** A pretend reader for the demo brand and development: two buttons on the kiosk play the customer's card. */
class SimulatedReader implements CardReader
{
    public function name(): string
    {
        return 'simulated';
    }

    public function start(KioskOrder $order): string
    {
        $ref = 'simk_'.Str::random(24);
        $this->write($ref, ['state' => 'pending', 'amount' => $order->chargePence(), 'refunds' => []]);

        return $ref;
    }

    public function find(string $ref): array
    {
        // Forgotten when the cache is emptied. Nobody paid real money, so that is the end of it.
        return ['state' => Cache::get("simulated-reader:{$ref}")['state'] ?? 'cancelled'];
    }

    public function answer(string $ref, bool $approve): void
    {
        $payment = $this->read($ref);
        if ($payment['state'] === 'pending') {
            $this->write($ref, ['state' => $approve ? 'approved' : 'declined'] + $payment);
        }
    }

    public function cancel(string $ref): void
    {
        $payment = Cache::get("simulated-reader:{$ref}");
        if ($payment && $payment['state'] === 'pending') {
            $this->write($ref, ['state' => 'cancelled'] + $payment);
        }
    }

    public function refund(string $ref, int $pence, string $key): void
    {
        $payment = $this->read($ref);
        $payment['refunds'][$key] = $pence;
        if ($payment['state'] !== 'approved' || array_sum($payment['refunds']) > $payment['amount']) {
            throw new PaymentFailed('Test payment: that is more than was paid.');
        }
        $this->write($ref, $payment);
    }

    /** @return array{state: string, amount: int, refunds: array<string, int>} */
    public function read(string $ref): array
    {
        return Cache::get("simulated-reader:{$ref}") ?? throw new PaymentFailed('Test payment not found.');
    }

    private function write(string $ref, array $payment): void
    {
        Cache::put("simulated-reader:{$ref}", $payment, now()->addDays(7));
    }
}
