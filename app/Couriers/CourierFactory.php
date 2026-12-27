<?php

namespace App\Couriers;

use App\Models\Integration;
use App\Tenancy\TenantContext;

/** The current brand's delivery company. */
class CourierFactory
{
    public function __construct(private TenantContext $context) {}

    /** Null when the brand has not connected one. */
    public function current(): ?Courier
    {
        $uber = Integration::active('uber');
        if ($uber) {
            return new UberDirect($uber->credentials);
        }

        return $this->maySimulate() ? app(SimulatedCourier::class) : null;
    }

    /** The one a delivery was booked with, even if the brand has turned it off since. */
    public function named(string $key): Courier
    {
        if ($key === 'simulated' && $this->maySimulate()) {
            return app(SimulatedCourier::class);
        }
        $uber = $key === 'uber' ? Integration::where('provider', 'uber')->first() : null;
        if (! $uber) {
            throw new CourierFailed('The courier account for this order is no longer connected.');
        }

        return new UberDirect($uber->credentials);
    }

    private function maySimulate(): bool
    {
        return (bool) $this->context->tenant()?->usesTestServices();
    }
}
