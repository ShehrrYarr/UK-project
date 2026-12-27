<?php

namespace App\Support;

use App\Enums\OnlineOrderState;
use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Tenancy\TenantContext;

/** The shop a customer is ordering from, kept in their session. Delivery or pickup is decided at checkout. */
class StoreVisit
{
    public function __construct(private TenantContext $context) {}

    public function shop(): ?Shop
    {
        $id = session($this->key().'.shop_id');
        $shop = $id ? Shop::with(['hours', 'deliveryAreas'])->find($id) : null;

        return $shop?->offersAny() ? $shop : null;
    }

    /** Where they searched from, to fill in at checkout. */
    public function postcode(): ?string
    {
        return session($this->key().'.postcode');
    }

    public function choose(Shop $shop, ?string $postcode): void
    {
        session([$this->key() => ['shop_id' => $shop->id, 'postcode' => $postcode ?? $this->postcode()]]);
    }

    /** Lets the storefront link back to an order that is still on its way. */
    public function remember(OnlineOrder $online): void
    {
        session(['store-order.'.$this->context->tenantId() => $online->token]);
    }

    public function lastToken(): ?string
    {
        return session('store-order.'.$this->context->tenantId());
    }

    public function currentOrder(): ?OnlineOrder
    {
        $token = $this->lastToken();
        $online = $token ? OnlineOrder::with(['shop', 'order', 'driver'])->where('token', $token)->where('created_at', '>', now()->subHours(6))->first() : null;

        return $online && $online->state !== OnlineOrderState::AwaitingPayment && ! (new TrackedOrder($online))->isFinished() ? $online : null;
    }

    private function key(): string
    {
        return 'store.'.$this->context->tenantId();
    }
}
