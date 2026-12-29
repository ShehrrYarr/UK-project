<?php

namespace App\Models;

use App\Enums\AmountType;
use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromoCode extends TenantModel
{
    public const FOR_WHOM = ['all' => 'Every order', 'once' => 'Once per customer', 'first' => 'First order only'];

    protected function casts(): array
    {
        return ['type' => AmountType::class, 'value' => 'decimal:2', 'min_spend' => 'decimal:2', 'last_day' => 'date:Y-m-d', 'max_uses' => 'integer', 'is_active' => 'boolean'];
    }

    /** Orders that used it. One that was rejected, never paid or cancelled gives its use back. */
    public function uses(): HasMany
    {
        return $this->hasMany(OnlineOrder::class)->tap(self::real(...));
    }

    /** The same at the kiosks. */
    public function kioskUses(): HasMany
    {
        return $this->hasMany(KioskOrder::class)->tap(self::realAtKiosk(...));
    }

    public static function normalise(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code));
    }

    public function describe(): string
    {
        return $this->type === AmountType::Percent ? qty($this->value).'% off' : money($this->value).' off';
    }

    public function hasEnded(): bool
    {
        return ! $this->is_active || ($this->last_day && $this->last_day->toDateString() < now(tenant_timezone())->toDateString());
    }

    /** Pence off, before the limit that every order keeps something to pay. */
    public function amount(int $subtotal): int
    {
        $value = Decimal::toPence($this->value);

        return $this->type === AmountType::Percent ? intdiv(2 * $subtotal * $value + 10000, 20000) : $value;
    }

    /** Why it cannot be used, or null. The person is only known once they have filled in the checkout. */
    public function problem(?int $subtotal = null, ?Customer $customer = null, ?string $email = null, ?string $phone = null): ?string
    {
        if ($this->hasEnded()) {
            return "{$this->code} has ended.";
        }
        if ($this->max_uses !== null && $this->uses()->count() + $this->kioskUses()->count() >= $this->max_uses) {
            return "{$this->code} has been used up.";
        }
        if ($subtotal !== null && $subtotal < Decimal::toPence($this->min_spend)) {
            return "{$this->code} needs an order of at least ".money($this->min_spend).'.';
        }
        if ($this->for_whom !== 'all' && ($customer || $email)) {
            $before = OnlineOrder::query()->tap(self::real(...))
                ->when($this->for_whom === 'once', fn (Builder $q) => $q->where('promo_code_id', $this->id))
                ->where(fn (Builder $q) => $q->when($customer, fn (Builder $q) => $q->orWhere('customer_id', $customer->id))
                    ->when($email, fn (Builder $q) => $q->orWhere('customer_email', $email))
                    ->when($phone, fn (Builder $q) => $q->orWhere('customer_phone', $phone)));
            $atKiosk = $customer && KioskOrder::where('customer_id', $customer->id)->tap(self::realAtKiosk(...))
                ->when($this->for_whom === 'once', fn (Builder $q) => $q->where('promo_code_id', $this->id))->exists();
            if ($atKiosk || $before->exists()) {
                return $this->for_whom === 'once' ? "You have already used {$this->code}." : "{$this->code} is for your first order only.";
            }
        }

        return null;
    }

    private static function realAtKiosk(Builder|HasMany $query): void
    {
        $query->where('state', '!=', KioskOrder::CLOSED)->whereDoesntHave('order', fn (Builder $q) => $q->where('status', OrderStatus::Cancelled));
    }

    private static function real(Builder|HasMany $query): void
    {
        $query->whereNotIn('state', [OnlineOrderState::Rejected, OnlineOrderState::Expired])
            ->whereDoesntHave('order', fn (Builder $q) => $q->where('status', OrderStatus::Cancelled));
    }
}
