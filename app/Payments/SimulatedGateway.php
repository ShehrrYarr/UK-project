<?php

namespace App\Payments;

use App\Models\OnlineOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Stands in for Stripe during development. GatewayFactory never returns it on a live server. */
class SimulatedGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'simulated';
    }

    public function publicKey(): string
    {
        return '';
    }

    public function start(OnlineOrder $order): array
    {
        $ref = 'sim_'.Str::random(24);
        $this->write($ref, ['state' => 'pending', 'amount' => $order->chargePence(), 'refunds' => []]);

        return ['ref' => $ref, 'secret' => $ref];
    }

    public function find(string $ref): array
    {
        $payment = $this->read($ref);

        return ['state' => $payment['state'], 'amount' => $payment['amount'], 'secret' => $ref];
    }

    public function authorise(string $ref): void
    {
        $this->move($ref, ['pending'], 'authorised');
    }

    public function capture(string $ref): void
    {
        $this->move($ref, ['authorised', 'captured'], 'captured');
    }

    public function release(string $ref): void
    {
        $this->move($ref, ['pending', 'authorised', 'released'], 'released');
    }

    public function refund(string $ref, int $pence, string $key): void
    {
        $payment = $this->read($ref);
        $payment['refunds'][$key] = $pence;
        if ($payment['state'] !== 'captured' || array_sum($payment['refunds']) > $payment['amount']) {
            throw new PaymentFailed('Test payment: that is more than was paid.');
        }
        $this->write($ref, $payment);
    }

    /** @return array{state: string, amount: int, refunds: array<string, int>} */
    public function read(string $ref): array
    {
        return Cache::get("simulated-payment:{$ref}") ?? throw new PaymentFailed('Test payment not found.');
    }

    private function move(string $ref, array $from, string $to): void
    {
        $payment = $this->read($ref);
        if (! in_array($payment['state'], $from, true)) {
            throw new PaymentFailed("Test payment is already {$payment['state']}.");
        }
        $this->write($ref, ['state' => $to] + $payment);
    }

    private function write(string $ref, array $payment): void
    {
        Cache::put("simulated-payment:{$ref}", $payment, now()->addDays(7));
    }
}
