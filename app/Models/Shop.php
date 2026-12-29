<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Shop extends TenantModel
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'prices_include_vat' => 'boolean',
            'allow_pay_later' => 'boolean',
            'block_out_of_stock' => 'boolean',
            'is_active' => 'boolean',
            'prep_minutes' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'online_enabled' => 'boolean',
            'collection_enabled' => 'boolean',
            'delivery_enabled' => 'boolean',
            'pay_on_collection' => 'boolean',
            'pay_on_delivery' => 'boolean',
            'auto_accept' => 'boolean',
            'accept_minutes' => 'integer',
            'delivery_minutes' => 'integer',
            'online_paused_until' => 'datetime',
            'closed_dates' => 'array',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'shop_user')->withTimestamps();
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ShopStock::class);
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    public function hours(): HasMany
    {
        return $this->hasMany(ShopHours::class);
    }

    public function deliveryAreas(): HasMany
    {
        return $this->hasMany(DeliveryArea::class);
    }

    /** "collection" or "delivery" is switched on, whatever the time. */
    public function offers(string $service): bool
    {
        return $this->is_active && $this->online_enabled && ($service === 'delivery' ? $this->delivery_enabled : $this->collection_enabled);
    }

    /** Takes online orders of any kind, whatever the time. */
    public function offersAny(): bool
    {
        return $this->offers('collection') || $this->offers('delivery');
    }

    /** What customers and staff call it; the database still says "collection". */
    public static function serviceName(string $service): string
    {
        return $service === 'delivery' ? 'delivery' : 'pickup';
    }

    public function isPaused(): bool
    {
        return $this->online_paused_until !== null && $this->online_paused_until->isFuture();
    }

    /** Customers can place this kind of order right now. */
    public function isTaking(string $service): bool
    {
        return $this->offers($service) && ! $this->isPaused() && $this->isOpenFor($service);
    }

    public function isOpenFor(string $service, ?CarbonImmutable $at = null): bool
    {
        return $this->openingAt($service, ($at ?? CarbonImmutable::now())->setTimezone(tenant_timezone())) !== null;
    }

    /** "11:00 to 02:45", or null when it does not open today. */
    public function hoursToday(string $service): ?string
    {
        $now = CarbonImmutable::now()->setTimezone(tenant_timezone());
        $hours = $this->openingAt($service, $now) ?? $this->openingOn($service, $now->startOfDay());

        return $hours ? $hours[0]->format('H:i').' to '.$hours[1]->format('H:i') : null;
    }

    public function nextOpening(string $service, ?CarbonImmutable $at = null): ?CarbonImmutable
    {
        $at = ($at ?? CarbonImmutable::now())->setTimezone(tenant_timezone());
        for ($i = 0; $i <= 14; $i++) {
            if (($open = $this->openingOn($service, $at->startOfDay()->addDays($i))) && $open[0]->gt($at)) {
                return $open[0];
            }
        }

        return null;
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null the opening and closing times that this local moment is between */
    private function openingAt(string $service, CarbonImmutable $at): ?array
    {
        // Yesterday's hours can run past midnight.
        foreach ([$at->startOfDay(), $at->subDay()->startOfDay()] as $day) {
            if (($open = $this->openingOn($service, $day)) && $at->gte($open[0]) && $at->lt($open[1])) {
                return $open;
            }
        }

        return null;
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null local opening and closing times for that calendar day */
    private function openingOn(string $service, CarbonImmutable $day): ?array
    {
        $row = $this->hours->first(fn (ShopHours $row) => $row->service === $service && $row->weekday === $day->isoWeekday());
        if ($row === null || in_array($day->toDateString(), $this->closed_dates ?? [], true)) {
            return null;
        }
        $opens = $day->setTimeFromTimeString($row->opens);
        $closes = $day->setTimeFromTimeString($row->closes);

        return [$opens, $closes->lte($opens) ? $closes->addDay() : $closes];
    }

    /** Where card payments made online go. Null: this branch takes none. */
    public function stripeAccount(): BelongsTo
    {
        return $this->belongsTo(StripeAccount::class);
    }

    public function tills(): HasMany
    {
        return $this->hasMany(Till::class);
    }
}
