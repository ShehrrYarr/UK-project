<?php

namespace App\Couriers;

use App\Models\OnlineOrder;
use Illuminate\Support\Facades\Cache;

/** Stands in for Uber Direct during development: it moves one step on every time it is asked. */
class SimulatedCourier implements Courier
{
    private const STEPS = ['pending', 'pickup', 'pickup_complete', 'dropoff', 'delivered'];

    public function key(): string
    {
        return 'simulated';
    }

    public function name(): string
    {
        return 'Test courier';
    }

    public function quote(OnlineOrder $online): array
    {
        return ['id' => "simq_{$online->id}", 'fee' => 595, 'minutes' => 35];
    }

    public function book(OnlineOrder $online, string $quoteId, string $attempt): array
    {
        $ref = 'sim_'.md5($attempt);
        Cache::add("simulated-courier:{$ref}", 0, now()->addDay());

        return $this->read($ref);
    }

    public function find(string $ref): array
    {
        $step = Cache::get("simulated-courier:{$ref}");
        if (is_int($step)) {
            Cache::put("simulated-courier:{$ref}", min($step + 1, 4), now()->addDay());
        }

        return $this->read($ref);
    }

    public function cancel(string $ref): void
    {
        if (Cache::get("simulated-courier:{$ref}", 0) >= 2) {
            throw new CourierFailed('Test courier: the food was already collected.');
        }
        Cache::put("simulated-courier:{$ref}", 'canceled', now()->addDay());
    }

    private function read(string $ref): array
    {
        $step = Cache::get("simulated-courier:{$ref}") ?? throw new CourierFailed('Test delivery not found.');

        return ['ref' => $ref, 'status' => is_int($step) ? self::STEPS[$step] : $step, 'url' => null, 'fee' => 595,
            'name' => $step !== 0 ? 'Test Rider' : null, 'phone' => null];
    }
}
