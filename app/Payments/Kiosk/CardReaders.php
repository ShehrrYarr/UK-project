<?php

namespace App\Payments\Kiosk;

use App\Payments\PaymentFailed;
use App\Tenancy\TenantContext;

/** The current brand's card readers at the kiosks. No card company has been chosen yet, see docs/DECISIONS.md. */
class CardReaders
{
    public function __construct(private TenantContext $context) {}

    /** Null when customers can only pay at the counter. */
    public function current(): ?CardReader
    {
        return $this->maySimulate() ? app(SimulatedReader::class) : null;
    }

    /** The reader an order was paid with, even if the brand has changed companies since. */
    public function named(?string $name): CardReader
    {
        if ($name === 'simulated' && $this->maySimulate()) {
            return app(SimulatedReader::class);
        }
        throw new PaymentFailed('The card reader for this order is no longer connected.');
    }

    private function maySimulate(): bool
    {
        return (bool) $this->context->tenant()?->usesTestServices();
    }
}
