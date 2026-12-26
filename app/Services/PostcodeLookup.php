<?php

namespace App\Services;

use App\Exceptions\PostcodeLookupFailed;
use App\Support\Postcode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Finds the coordinates of a UK postcode with postcodes.io (free, no key). Only the postcode is sent. */
class PostcodeLookup
{
    /**
     * @return array{postcode: string, lat: float, lng: float}|null null when the postcode does not exist
     *
     * @throws PostcodeLookupFailed
     */
    public function find(?string $postcode): ?array
    {
        $postcode = Postcode::normalise($postcode);
        if ($postcode === null) {
            return null;
        }

        $key = 'postcode:'.str_replace(' ', '', $postcode);
        if ($saved = Cache::get($key)) {
            return $saved;
        }

        try {
            $response = Http::timeout(5)->connectTimeout(3)->acceptJson()
                ->get(rtrim(config('services.postcodes.url'), '/').'/postcodes/'.rawurlencode($postcode));
        } catch (ConnectionException $e) {
            throw new PostcodeLookupFailed('The postcode service could not be reached.', previous: $e);
        }
        if ($response->status() === 404) {
            return null;
        }
        $lat = $response->json('result.latitude');
        $lng = $response->json('result.longitude');
        if (! $response->successful()) {
            throw new PostcodeLookupFailed("The postcode service answered with status {$response->status()}.");
        }
        if ($lat === null || $lng === null) {
            return null; // a few valid postcodes, such as BFPO, have no location
        }

        $found = ['postcode' => $postcode, 'lat' => (float) $lat, 'lng' => (float) $lng];
        Cache::put($key, $found, now()->addDays(90));

        return $found;
    }

    /**
     * The postcode nearest to a place, for customers who share their location.
     *
     * @throws PostcodeLookupFailed
     */
    public function nearest(float $lat, float $lng): ?string
    {
        try {
            // Three decimals is about 100 metres: enough to suggest a postcode without sending the exact spot.
            $response = Http::timeout(5)->connectTimeout(3)->acceptJson()->get(rtrim(config('services.postcodes.url'), '/').'/postcodes',
                ['lat' => round($lat, 3), 'lon' => round($lng, 3), 'limit' => 1, 'radius' => 1000]);
        } catch (ConnectionException $e) {
            throw new PostcodeLookupFailed('The postcode service could not be reached.', previous: $e);
        }

        return Postcode::normalise($response->json('result.0.postcode'));
    }
}
