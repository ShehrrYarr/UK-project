<?php

namespace App\Models;

use App\Payments\StripeGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One of a brand's own Stripe accounts. The money of every branch that uses it goes there. */
class StripeAccount extends TenantModel
{
    /** Never leaves the server, not even in an error report. */
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'is_active' => 'boolean'];
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    public function onlineOrders(): HasMany
    {
        return $this->hasMany(OnlineOrder::class);
    }

    /** Card payments that still have to be taken or released, which only works with the keys they were made with. */
    public function openPayments(): HasMany
    {
        return $this->onlineOrders()->whereNotNull('payment_ref')->where(fn (Builder $query) => $query->whereIn('payment_state', ['pending', 'authorised']));
    }

    public function gateway(): StripeGateway
    {
        return new StripeGateway($this->credentials['public_key'], $this->credentials['secret_key']);
    }

    public function usesTestKeys(): bool
    {
        return StripeGateway::isTestKey($this->credentials['public_key']);
    }

    public function webhookAddress(): string
    {
        return $this->tenant->address("stripe/webhook/{$this->id}");
    }

    /** Enough of a saved key to recognise it. */
    public function masked(string $key): string
    {
        $value = $this->credentials[$key] ?? '';

        return $value === '' ? '' : '••••'.substr($value, -4);
    }
}
