<?php

namespace App\Couriers;

use App\Models\Integration;

/** The current brand's delivery company. */
class CourierFactory
{
    /** Null when the brand has not connected one. */
    public function current(): ?Courier
    {
        $uber = Integration::active('uber');
        if ($uber) {
            return new UberDirect($uber->credentials);
        }

        return app()->environment('local', 'testing') ? app(SimulatedCourier::class) : null;
    }

    /** The one a delivery was booked with, even if the brand has turned it off since. */
    public function named(string $key): Courier
    {
        if ($key === 'simulated' && app()->environment('local', 'testing')) {
            return app(SimulatedCourier::class);
        }
        $uber = $key === 'uber' ? Integration::where('provider', 'uber')->first() : null;
        if (! $uber) {
            throw new CourierFailed('The courier account for this order is no longer connected.');
        }

        return new UberDirect($uber->credentials);
    }
}
