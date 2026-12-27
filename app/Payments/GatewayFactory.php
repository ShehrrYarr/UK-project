<?php

namespace App\Payments;

use App\Models\Integration;
use App\Tenancy\TenantContext;

/** The current brand's way of taking card payments online. */
class GatewayFactory
{
    public function __construct(private TenantContext $context) {}

    /** Null when the brand has not set up card payments. */
    public function current(): ?PaymentGateway
    {
        $stripe = Integration::active('stripe');
        if ($stripe) {
            return new StripeGateway($stripe->credentials['public_key'], $stripe->credentials['secret_key']);
        }

        return $this->maySimulate() ? app(SimulatedGateway::class) : null;
    }

    /** The gateway an order was started with, even if the brand has changed its settings since. */
    public function named(string $name): PaymentGateway
    {
        if ($name === 'simulated' && $this->maySimulate()) {
            return app(SimulatedGateway::class);
        }
        $stripe = $name === 'stripe' ? Integration::where('provider', 'stripe')->first() : null;
        if (! $stripe) {
            throw new PaymentFailed('The card payment account for this order is no longer connected.');
        }

        return new StripeGateway($stripe->credentials['public_key'], $stripe->credentials['secret_key']);
    }

    private function maySimulate(): bool
    {
        return (bool) $this->context->tenant()?->usesTestServices();
    }
}
