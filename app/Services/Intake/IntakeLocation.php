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

    /**
     * A typed address: the candidate and whether it is precise enough to propose as a pin (a house,
     * a building or a numbered street address). Vaguer results are not trusted at all.
     *
     * @return array{address: string, latitude: float, longitude: float, precise: bool}|null
     */
    public function geocode(string $address, int $merchantId): ?array
    {
        $r = $this->geocoder->geocodeDetailed($address, $merchantId);
        if (!$r) {
            return null;
        }
        $precise = !$r['partial_match'] && (
            in_array($r['location_type'], config('intake.precise_location_types'), true)
            || array_intersect($r['types'], config('intake.precise_result_types'))
        );
        return ['address' => $r['formatted_address'], 'latitude' => (float) $r['latitude'], 'longitude' => (float) $r['longitude'], 'precise' => (bool) $precise];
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
