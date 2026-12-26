<?php

namespace App\Services;

use App\Exceptions\PostcodeLookupFailed;
use App\Models\DeliveryArea;
use App\Models\Shop;
use App\Support\Decimal;
use App\Support\Distance;
use App\Support\Postcode;

/** Says whether a shop delivers to a postcode, and for how much. */
class DeliveryQuoter
{
    public function __construct(private PostcodeLookup $postcodes) {}

    /**
     * @return array{fee: int, min_order: int, miles: ?float, lat: ?float, lng: ?float, postcode: string}|null money in pence;
     *                                                                                                         null when it is outside the delivery area
     *
     * @throws PostcodeLookupFailed only when the shop charges by distance, which cannot be worked out without a location
     */
    public function quote(Shop $shop, string $postcode): ?array
    {
        $postcode = Postcode::normalise($postcode);
        if ($postcode === null) {
            return null;
        }

        $byDistance = $shop->delivery_by === 'distance';
        try {
            $place = $this->postcodes->find($postcode);
        } catch (PostcodeLookupFailed $e) {
            if ($byDistance) {
                throw $e;
            }
            $place = null;
        }
        $miles = $place && $shop->latitude !== null && $shop->longitude !== null
            ? Distance::miles($shop->latitude, $shop->longitude, $place['lat'], $place['lng']) : null;

        $areas = $shop->deliveryAreas->where('type', $shop->delivery_by);
        $area = $byDistance
            ? ($miles === null ? null : $areas->sortBy(fn (DeliveryArea $area) => (float) $area->max_miles)->first(fn (DeliveryArea $area) => $miles <= (float) $area->max_miles))
            // The most specific area wins, so "NW1 8" can cost less than the rest of NW1.
            : $areas->sortByDesc(fn (DeliveryArea $area) => strlen($area->postcode))->first(fn (DeliveryArea $area) => Postcode::isWithin($postcode, $area->postcode));

        return $area ? [
            'fee' => Decimal::toPence($area->fee), 'min_order' => Decimal::toPence($area->min_order),
            'miles' => $miles === null ? null : round($miles, 1), 'lat' => $place['lat'] ?? null, 'lng' => $place['lng'] ?? null, 'postcode' => $postcode,
        ] : null;
    }
}
