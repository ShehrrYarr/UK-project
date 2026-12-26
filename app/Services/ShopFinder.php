<?php

namespace App\Services;

use App\Exceptions\PostcodeLookupFailed;
use App\Models\Shop;
use App\Support\Distance;
use Illuminate\Database\Eloquent\Collection;

/** Lists the shops that take online orders, nearest first. */
class ShopFinder
{
    public function __construct(private DeliveryQuoter $quoter) {}

    /** @return Collection<int, Shop> */
    public function shops(): Collection
    {
        return Shop::with(['hours', 'deliveryAreas'])->where('is_active', true)->where('online_enabled', true)
            ->where(fn ($query) => $query->where('collection_enabled', true)->orWhere('delivery_enabled', true))->orderBy('name')->get();
    }

    /**
     * @param  array{lat: float, lng: float}|null  $from
     * @return list<array<string, mixed>>
     */
    public function near(?array $from, ?string $postcode): array
    {
        return $this->shops()->map(fn (Shop $shop) => $this->describe($shop, $from, $postcode))
            ->sortBy(fn (array $shop) => [$shop['miles'] ?? INF, $shop['name']])->values()->all();
    }

    /** @return array<string, mixed> */
    public function describe(Shop $shop, ?array $from = null, ?string $postcode = null): array
    {
        $delivery = $this->service($shop, 'delivery');
        if ($delivery['on'] && $postcode) {
            try {
                $quote = $this->quoter->quote($shop, $postcode);
                $delivery['quote'] = $quote ? ['fee' => $quote['fee'], 'min_order' => $quote['min_order']] : null;
                $delivery['reaches'] = $quote !== null;
            } catch (PostcodeLookupFailed) {
                $delivery['reaches'] = null; // unknown
            }
        }

        return [
            'id' => $shop->id, 'name' => $shop->name, 'address' => $shop->address, 'postcode' => $shop->postcode, 'phone' => $shop->phone,
            'lat' => $shop->latitude, 'lng' => $shop->longitude,
            'miles' => $from && $shop->latitude !== null && $shop->longitude !== null ? round(Distance::miles($from['lat'], $from['lng'], $shop->latitude, $shop->longitude), 1) : null,
            'collection' => $this->service($shop, 'collection'), 'delivery' => $delivery,
        ];
    }

    /** @return array{on: bool, open: bool, text: string, minutes: int} */
    private function service(Shop $shop, string $service): array
    {
        $on = $shop->offers($service);
        $open = $on && $shop->isTaking($service);
        $next = $on && ! $open ? $shop->nextOpening($service) : null;

        return [
            'on' => $on, 'open' => $open, 'minutes' => $shop->prep_minutes + ($service === 'delivery' ? $shop->delivery_minutes : 0),
            'text' => match (true) {
                ! $on => 'Not available',
                $open => 'Open now',
                $shop->isPaused() => 'Paused until '.local_time($shop->online_paused_until, 'H:i'),
                $next === null => 'Closed',
                default => 'Opens '.($next->isToday() ? '' : ($next->isTomorrow() ? 'tomorrow ' : $next->format('D j M').' ')).'at '.$next->format('H:i'),
            },
        ];
    }
}
