<?php

namespace App\Payments;

use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Models\StripeAccount;
use App\Tenancy\TenantContext;

/** Finds the card payment account of a branch, or of an order that was already placed. */
class GatewayFactory
{
    public function __construct(private TenantContext $context) {}

    /** Null when this branch takes no cards online. It never falls back to another account, because that is someone else's money. */
    public function forShop(Shop $shop): ?PaymentGateway
    {
        // Anyone can log in to the demo brand, so it never uses a real account.
        if ($this->context->tenant()?->is_demo) {
            return app(SimulatedGateway::class);
        }
        if ($shop->stripeAccount) {
            return $shop->stripeAccount->is_active ? $shop->stripeAccount->gateway() : null;
        }

        return $this->maySimulate() && ! StripeAccount::exists() ? app(SimulatedGateway::class) : null;
    }

    /** The account an order was started with, even if the branch uses another one since. */
    public function forOrder(OnlineOrder $online): PaymentGateway
    {
        if ($online->payment_gateway === 'simulated' && $this->maySimulate()) {
            return app(SimulatedGateway::class);
        }
        if ($online->payment_gateway === 'stripe' && $online->stripeAccount) {
            return $online->stripeAccount->gateway();
        }
        throw new PaymentFailed('The card payment account for this order is no longer connected.');
    }

    private function maySimulate(): bool
    {
        return (bool) $this->context->tenant()?->usesTestServices();
    }
}
