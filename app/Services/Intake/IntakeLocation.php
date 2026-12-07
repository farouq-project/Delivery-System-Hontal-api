<?php

namespace App\Services\Intake;

use App\Models\Depot;
use App\Models\MerchantBranch;
use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Services\Geocoding\GoogleGeocodingService;
use App\Services\GoogleMapsLinkService;
use App\Services\LocationService;

/**
 * Locations for the bot: what a typed address, a shared location or a Maps link points to, and
 * whether it lies inside the merchant's delivery radius from its nearest depot or branch.
 */
class IntakeLocation
{
    public function __construct(
        private readonly GoogleGeocodingService $geocoder,
        private readonly GoogleMapsLinkService $links,
    ) {}

    /** Google result types that only name an area (a city, district, postcode): never a delivery point */
    public const AREA_TYPES = ['country', 'administrative_area_level_1', 'administrative_area_level_2', 'administrative_area_level_3',
                               'administrative_area_level_4', 'locality', 'postal_code', 'colloquial_area', 'political'];

    /**
     * A typed address: a point to propose as a pin, which the customer then confirms. Google is
     * asked with a bias towards the merchant's area; a house, an interpolated street address or a
     * street / complex centre (ROOFTOP, RANGE_INTERPOLATED, GEOMETRIC_CENTER) counts, a city or
     * district alone does not. Nothing usable: Places text search. The point must lie inside the
     * service area (no radius set: within 50 km), else the customer is asked for a shared location.
     *
     * @return array{address: string, latitude: float, longitude: float, precise: bool, via: string}|null
     */
    public function geocode(string $address, int $merchantId): ?array
    {
        // "… no 6 kak": a word addressed to the shop is not part of the address
        $address = trim(preg_replace('/[\s,.!]+(kak|ka|kk|kakak|min|mas|mba|mbak|ya|yaa|ok|oke|dong|nya)?[\s,.!🙏😊]*$/iu', '', trim($address))) ?: $address;
        $center = self::center($merchantId);
        $fallback = null;
        // As typed first; biased to the merchant's area only when that finds nothing usable there
        foreach (array_unique([null, $center ? self::bounds($center) : null]) as $bounds) {
            $r = $this->geocoder->geocodeDetailed($address, $merchantId, $bounds);
            if ($r && self::pinnable($r) && self::inArea($merchantId, (float) $r['latitude'], (float) $r['longitude'])) {
                return ['address' => $r['formatted_address'], 'latitude' => (float) $r['latitude'], 'longitude' => (float) $r['longitude'], 'precise' => true, 'via' => 'geocoding'];
            }
            $fallback ??= $r;
        }
        $p = $this->geocoder->placeSearch($address, $merchantId, $center);
        if ($p && ($p['types'] === [] || array_diff($p['types'], self::AREA_TYPES) !== []) && self::inArea($merchantId, $p['latitude'], $p['longitude'])) {
            return ['address' => $p['formatted_address'], 'latitude' => $p['latitude'], 'longitude' => $p['longitude'], 'precise' => true, 'via' => 'places'];
        }
        return $fallback ? ['address' => $fallback['formatted_address'], 'latitude' => (float) $fallback['latitude'],
                            'longitude' => (float) $fallback['longitude'], 'precise' => false, 'via' => 'geocoding'] : null;
    }

    /** A geocoding result precise enough to put a pin on (the customer still confirms it) */
    public static function pinnable(array $r): bool
    {
        return in_array($r['location_type'] ?? null, ['ROOFTOP', 'RANGE_INTERPOLATED', 'GEOMETRIC_CENTER'], true)
            && array_diff($r['types'] ?? [], self::AREA_TYPES) !== [];
    }

    /** Inside the delivery radius from the nearest depot or branch; without a radius, within 50 km */
    public static function inArea(int $merchantId, float $lat, float $lng): bool
    {
        $area = self::serviceArea($merchantId, $lat, $lng);
        return $area['radius'] !== null ? $area['inside'] : ($area['km'] === null || $area['km'] <= 50);
    }

    /** The merchant's depot (or first active depot / branch) as [lat, lng] */
    public static function center(int $merchantId): ?array
    {
        $s = MerchantSetting::withoutGlobalScopes()->where('merchant_id', $merchantId)->first(['depot_latitude', 'depot_longitude']);
        if ($s?->depot_latitude && $s?->depot_longitude) {
            return [(float) $s->depot_latitude, (float) $s->depot_longitude];
        }
        $d = Depot::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('is_active', true)->whereNotNull('latitude')->first(['latitude', 'longitude']);
        if ($d) {
            return [(float) $d->latitude, (float) $d->longitude];
        }
        $b = MerchantBranch::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('is_active', true)->whereNotNull('depot_latitude')->first(['depot_latitude', 'depot_longitude']);
        return $b ? [(float) $b->depot_latitude, (float) $b->depot_longitude] : null;
    }

    /** About 25 km around a point, as the Geocoding API's "bounds" bias */
    public static function bounds(array $center): string
    {
        [$lat, $lng] = $center;
        return sprintf('%.5f,%.5f|%.5f,%.5f', $lat - 0.23, $lng - 0.23, $lat + 0.23, $lng + 0.23);
    }

    public function reverse(float $lat, float $lng): ?string
    {
        return $this->geocoder->reverseGeocode($lat, $lng);
    }

    /** Coordinates from the first Google Maps link in a text, if any */
    public function fromMapsLink(string $text): ?array
    {
        if (!preg_match_all('~https?://\S+~u', $text, $m)) {
            return null;
        }
        foreach ($m[0] as $url) {
            $url = rtrim($url, '.,)');
            if ($this->links->isGoogleMapsUrl($url) && ($c = $this->links->extractCoordinates($url))) {
                return ['latitude' => (float) $c['latitude'], 'longitude' => (float) $c['longitude'], 'url' => $url];
            }
        }
        return null;
    }

    /**
     * Distance to the nearest active depot or branch, and whether that is inside the merchant's
     * delivery radius (no radius set: everywhere is inside).
     *
     * @return array{km: ?float, radius: ?int, inside: bool}
     */
    public static function serviceArea(int $merchantId, float $lat, float $lng): array
    {
        $settings = MerchantSetting::withoutGlobalScopes()->where('merchant_id', $merchantId)->first();
        $points = [];
        if ($settings?->depot_latitude && $settings?->depot_longitude) {
            $points[] = [$settings->depot_latitude, $settings->depot_longitude];
        }
        foreach (Depot::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('is_active', true)
                     ->whereNotNull('latitude')->get(['latitude', 'longitude']) as $d) {
            $points[] = [$d->latitude, $d->longitude];
        }
        foreach (MerchantBranch::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('is_active', true)
                     ->whereNotNull('depot_latitude')->get(['depot_latitude', 'depot_longitude']) as $b) {
            $points[] = [$b->depot_latitude, $b->depot_longitude];
        }

        $km = $points ? min(array_map(fn ($p) => LocationService::distance((float) $p[0], (float) $p[1], $lat, $lng), $points)) : null;
        $radius = $settings?->max_delivery_radius_km ? (int) $settings->max_delivery_radius_km : null;
        return ['km' => $km !== null ? round($km, 1) : null, 'radius' => $radius, 'inside' => $radius === null || $km === null || $km <= $radius];
    }
}
