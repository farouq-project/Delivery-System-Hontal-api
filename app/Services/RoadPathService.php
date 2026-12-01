<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Road paths for the live map, from openrouteservice (HeiGIT).
 *
 * A path is a list of [lat, lng] points in visiting order. The answer is cached by the exact
 * points, so the same stops in the same order are fetched once — the map refreshing every
 * 30 seconds costs nothing. A failure is remembered briefly and the map falls back to
 * straight lines; a 429 (quota) pauses all requests for a few minutes.
 *
 * Free plan: 2,000 directions requests a day, 40 a minute.
 */
class RoadPathService
{
    /** Waypoints per directions request (public API limit). */
    public const MAX_WAYPOINTS = 50;

    private const CACHE_SECONDS   = 7 * 86400;
    private const FAILURE_SECONDS = 300;
    private const COOLDOWN_SECONDS = 180;
    private const COOLDOWN_KEY    = 'road-path:cooldown';

    /** How far (m) a stop may be from the nearest road and still be routed. */
    private const SNAP_RADIUS_M = 2000;

    public function isConfigured(): bool
    {
        return (string) config('services.heigit.key') !== '';
    }

    /**
     * @param  array<int, array<int, array{0: float, 1: float}>>  $paths
     * @return array<int, array{polylines: string[], distance_m: int, duration_s: int}|null>
     */
    public function many(array $paths): array
    {
        return array_map(fn (array $points) => $this->path($points), $paths);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points [lat, lng]
     * @return array{polylines: string[], distance_m: int, duration_s: int}|null
     */
    public function path(array $points): ?array
    {
        $points = $this->clean($points);
        if (count($points) < 2 || ! $this->isConfigured()) {
            return null;
        }

        // The URL holds the travel profile, so changing it fetches fresh paths
        $key    = 'road-path:' . sha1(config('services.heigit.directions_url') . json_encode($points));
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached ?: null;          // false = failed a moment ago
        }
        if (Cache::has(self::COOLDOWN_KEY)) {
            return null;
        }

        $result = ['polylines' => [], 'distance_m' => 0, 'duration_s' => 0];

        // Long routes go in pieces that share their end/start point
        for ($start = 0; $start < count($points) - 1; $start += self::MAX_WAYPOINTS - 1) {
            $piece = $this->request(array_slice($points, $start, self::MAX_WAYPOINTS));
            if ($piece === null) {
                Cache::put($key, false, self::FAILURE_SECONDS);
                return null;
            }
            $result['polylines'][] = $piece['geometry'];
            $result['distance_m'] += (int) round($piece['distance']);
            $result['duration_s'] += (int) round($piece['duration']);
        }

        Cache::put($key, $result, self::CACHE_SECONDS);
        return $result;
    }

    /** Rounds to ~1 m and drops repeated points (two stops at one address). */
    private function clean(array $points): array
    {
        $out = [];
        foreach ($points as $p) {
            $point = [round((float) $p[0], 5), round((float) $p[1], 5)];
            if ($out && end($out) === $point) {
                continue;
            }
            $out[] = $point;
        }
        return $out;
    }

    /** One directions request. Returns the encoded geometry, distance and duration, or null. */
    private function request(array $points): ?array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => (string) config('services.heigit.key'),
                'Accept'        => 'application/json',
            ])->timeout(10)->post(config('services.heigit.directions_url'), [
                'coordinates'  => array_map(fn ($p) => [$p[1], $p[0]], $points), // [lng, lat]
                'radiuses'     => array_fill(0, count($points), self::SNAP_RADIUS_M),
                'instructions' => false,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ROAD PATH] request failed', ['error' => $e->getMessage()]);
            return null;
        }

        if ($response->status() === 429) {
            Cache::put(self::COOLDOWN_KEY, true, self::COOLDOWN_SECONDS);
            Log::warning('[ROAD PATH] quota reached, pausing requests');
            return null;
        }

        $route = $response->json('routes.0');
        if (! $response->successful() || ! is_array($route) || empty($route['geometry'])) {
            Log::warning('[ROAD PATH] no route', ['status' => $response->status(), 'error' => $response->json('error')]);
            return null;
        }

        return [
            'geometry' => $route['geometry'],
            'distance' => $route['summary']['distance'] ?? 0,
            'duration' => $route['summary']['duration'] ?? 0,
        ];
    }
}
