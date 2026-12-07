<?php

namespace App\Services\Geocoding;

use App\Models\GoogleApiUsageLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GoogleGeocodingService
{
    private string $apiKey;
    private int $cacheTtl = 86400; // 24 hours

    public function __construct()
    {
        $this->apiKey = config('services.google.maps_api_key', '');
    }

    public function geocode(string $address, ?int $merchantId = null): ?array
    {
        if (empty($this->apiKey) || $this->apiKey === 'YOUR_GOOGLE_MAPS_API_KEY_HERE') {
            return $this->mockGeocode($address);
        }

        $cacheKey = 'geo:' . md5(strtolower(trim($address)));
        $cacheHit = Cache::has($cacheKey);

        $startTime = microtime(true);

        $result = Cache::remember($cacheKey, $this->cacheTtl, function () use ($address) {
            try {
                $response = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'address'    => $address,
                    'region'     => 'id',
                    'components' => 'country:ID',
                    'language'   => 'id',
                    'key'        => $this->apiKey,
                ]);

                $data = $response->json();

                if (($data['status'] ?? '') !== 'OK' || empty($data['results'])) {
                    Log::warning('Geocoding failed', ['address' => $address, 'status' => $data['status'] ?? 'unknown']);
                    return null;
                }

                $r = $data['results'][0];
                return [
                    'formatted_address' => $r['formatted_address'],
                    'latitude'          => $r['geometry']['location']['lat'],
                    'longitude'         => $r['geometry']['location']['lng'],
                    'place_id'          => $r['place_id'],
                ];
            } catch (\Exception $e) {
                Log::error('Geocoding exception', ['address' => $address, 'error' => $e->getMessage()]);
                return null;
            }
        });

        // Log all requests — cache hits are free (estimated_units = 0) but still tracked
        // so future analytics can show hit ratio and total request volume accurately.
        $responseTimeMs = $cacheHit ? null : (int) round((microtime(true) - $startTime) * 1000);

        if ($result && $merchantId) {
            $this->logUsage($merchantId, 'geocoding', 1, $cacheHit, $cacheKey, $responseTimeMs);
        }

        return $result;
    }

    /**
     * Like geocode(), plus how precise the match is (geometry.location_type, result types,
     * partial_match), so a vague match is never taken for the exact place. Cached apart.
     *
     * @return array{formatted_address: string, latitude: float, longitude: float, place_id: ?string,
     *               location_type: ?string, types: list<string>, partial_match: bool}|null
     */
    public function geocodeDetailed(string $address, ?int $merchantId = null, ?string $bounds = null): ?array
    {
        if (empty($this->apiKey) || $this->apiKey === 'YOUR_GOOGLE_MAPS_API_KEY_HERE') {
            return $this->mockGeocode($address) + ['location_type' => 'ROOFTOP', 'types' => ['street_address'], 'partial_match' => false];
        }

        $cacheKey = 'geo2:' . md5(strtolower(trim($address)) . '|' . $bounds);
        $cacheHit = Cache::has($cacheKey);
        $startTime = microtime(true);

        $result = Cache::remember($cacheKey, $this->cacheTtl, function () use ($address, $bounds) {
            try {
                // bounds ("lat,lng|lat,lng") prefers results in the merchant's area without excluding others
                $data = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', array_filter([
                    'address' => $address, 'region' => 'id', 'components' => 'country:ID', 'language' => 'id', 'bounds' => $bounds, 'key' => $this->apiKey,
                ]))->json();
                if (($data['status'] ?? '') !== 'OK' || empty($data['results'])) {
                    return null;
                }
                $r = $data['results'][0];
                return [
                    'formatted_address' => $r['formatted_address'],
                    'latitude'          => $r['geometry']['location']['lat'],
                    'longitude'         => $r['geometry']['location']['lng'],
                    'place_id'          => $r['place_id'] ?? null,
                    'location_type'     => $r['geometry']['location_type'] ?? null,
                    'types'             => $r['types'] ?? [],
                    'partial_match'     => (bool) ($r['partial_match'] ?? false),
                ];
            } catch (\Exception $e) {
                Log::warning('Geocoding exception', ['error' => $e->getMessage()]);
                return null;
            }
        });

        if ($result && $merchantId) {
            $this->logUsage($merchantId, 'geocoding', 1, $cacheHit, $cacheKey, $cacheHit ? null : (int) round((microtime(true) - $startTime) * 1000));
        }
        return $result;
    }

    /**
     * Places Text Search (New), for addresses and places the Geocoding API does not pin
     * ("Perum Griya Asri Blok C7", "warung bu Iis dekat SDN 2"). Null when nothing is found or
     * the Places API is not enabled for the key.
     *
     * @return array{formatted_address: string, latitude: float, longitude: float, name: ?string, types: list<string>}|null
     */
    public function placeSearch(string $query, ?int $merchantId = null, ?array $near = null): ?array
    {
        if (empty($this->apiKey) || $this->apiKey === 'YOUR_GOOGLE_MAPS_API_KEY_HERE') {
            return null;
        }
        $cacheKey = 'place1:' . md5(strtolower(trim($query)) . '|' . json_encode($near));
        $cacheHit = Cache::has($cacheKey);
        $result = Cache::remember($cacheKey, $this->cacheTtl, function () use ($query, $near) {
            try {
                $response = Http::timeout(10)->withHeaders([
                    'X-Goog-Api-Key' => $this->apiKey,
                    'X-Goog-FieldMask' => 'places.displayName,places.formattedAddress,places.location,places.types',
                ])->post('https://places.googleapis.com/v1/places:searchText', array_filter([
                    'textQuery' => $query, 'languageCode' => 'id', 'regionCode' => 'ID', 'pageSize' => 1,
                    'locationBias' => $near ? ['circle' => ['center' => ['latitude' => $near[0], 'longitude' => $near[1]], 'radius' => 20000.0]] : null,
                ]));
                $place = $response->json('places.0');
                if ($response->failed() || !$place || !isset($place['location']['latitude'])) {
                    if ($response->failed()) {
                        Log::warning('Places text search failed', ['status' => $response->status()]);
                    }
                    return false; // cached as "nothing" so a failing query is not repeated for a day
                }
                return [
                    'formatted_address' => $place['formattedAddress'] ?? ($place['displayName']['text'] ?? $query),
                    'latitude' => (float) $place['location']['latitude'], 'longitude' => (float) $place['location']['longitude'],
                    'name' => $place['displayName']['text'] ?? null, 'types' => $place['types'] ?? [],
                ];
            } catch (\Exception $e) {
                Log::warning('Places text search exception', ['error' => $e->getMessage()]);
                return false;
            }
        });
        if ($result && $merchantId) {
            $this->logUsage($merchantId, 'places_text_search', 1, $cacheHit, $cacheKey);
        }
        return $result ?: null;
    }

    public function reverseGeocode(float $lat, float $lng): ?string
    {
        if (empty($this->apiKey) || $this->apiKey === 'YOUR_GOOGLE_MAPS_API_KEY_HERE') {
            return "Jl. Demo {$lat},{$lng}";
        }

        $cacheKey = 'revgeo:' . round($lat, 5) . ':' . round($lng, 5);

        return Cache::remember($cacheKey, $this->cacheTtl, function () use ($lat, $lng) {
            try {
                $response = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'latlng' => "{$lat},{$lng}",
                    'key'    => $this->apiKey,
                ]);

                $data = $response->json();

                if (($data['status'] ?? '') !== 'OK' || empty($data['results'])) {
                    return null;
                }

                return $data['results'][0]['formatted_address'];
            } catch (\Exception $e) {
                return null;
            }
        });
    }

    private function logUsage(
        int $merchantId,
        string $apiType,
        int $units = 1,
        bool $cacheHit = false,
        ?string $cacheKey = null,
        ?int $responseTimeMs = null
    ): void {
        try {
            GoogleApiUsageLog::create([
                'merchant_id'      => $merchantId,
                'api_type'         => $apiType,
                'request_count'    => 1,
                'estimated_units'  => $cacheHit ? 0 : $units,
                'cache_hit'        => $cacheHit,
                'cache_key'        => $cacheKey,
                'response_time_ms' => $responseTimeMs,
            ]);
        } catch (\Throwable $e) {
            Log::warning('GoogleGeocodingService: failed to log API usage', ['error' => $e->getMessage()]);
        }
    }

    private function mockGeocode(string $address): array
    {
        // Bandung area mock coordinates for development without API key
        $bandungPoints = [
            [-6.9175, 107.6191], [-6.9049, 107.6146], [-6.8921, 107.6083],
            [-6.9344, 107.6278], [-6.9222, 107.6312], [-6.8876, 107.6234],
            [-6.9112, 107.6445], [-6.9267, 107.6523], [-6.9389, 107.6418],
            [-6.9001, 107.6567], [-6.8953, 107.6389], [-6.9234, 107.5978],
        ];

        $hash = crc32($address);
        $point = $bandungPoints[abs($hash) % count($bandungPoints)];

        return [
            'formatted_address' => $address . ', Bandung, Jawa Barat',
            'latitude'          => $point[0] + (($hash % 100) / 10000),
            'longitude'         => $point[1] + (($hash % 100) / 10000),
            'place_id'          => 'mock_' . md5($address),
        ];
    }
}
