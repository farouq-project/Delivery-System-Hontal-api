<?php

namespace App\Services\RoutingEngine\Preprocessing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Distances along the roads between points, for ordering stops. Straight lines mislead in the
 * housing estates the drivers serve: lakes, gates and dead ends made today's Kencana Lima routes
 * about three times longer by road than in a straight line.
 *
 * openrouteservice (HeiGIT) matrix with the cycling profile, as for the live map's street routes:
 * it takes the small roads and alleys a motorbike uses, where the car profile cannot enter gated
 * estates. Times are worked out from the road distance at the engine's usual 25 km/h (cycling
 * times would be too slow for a motorbike). Large sets are asked in blocks of rows (the free plan
 * allows about 3,500 cells per request); answers are cached for a day.
 *
 * Without a key, above MAX_POINTS, or when the service fails, straight lines are used, and the
 * result says so.
 */
class RoadMatrix
{
    public const MAX_CELLS_PER_REQUEST = 3500;
    public const MAX_POINTS = 100; // 10,000 cells: 3 requests (routes are generated while the admin waits)
    private const SPEED_KMH = 25.0;

    public function __construct(private HaversineMatrix $straight) {}

    public function isConfigured(): bool
    {
        return (string) config('services.heigit.key') !== '';
    }

    /**
     * @param list<array{lat: float|string, lng: float|string}> $points index 0 = the start (depot)
     * @return array{matrix: array<int, array<int, array{distance_m: float, duration_min: float}>>, source: string}
     *               source: "road" or "straight" (fallback)
     */
    public function build(array $points): array
    {
        $points = array_values(array_map(fn ($p) => ['lat' => round((float) $p['lat'], 6), 'lng' => round((float) $p['lng'], 6)], $points));
        $n = count($points);
        if ($n < 2 || !$this->isConfigured() || $n > self::MAX_POINTS) {
            return ['matrix' => $this->straight->build($points), 'source' => 'straight'];
        }
        $key = 'road-matrix:' . md5(json_encode($points));
        $distances = Cache::get($key);
        if (!is_array($distances)) {
            $distances = $this->fetch($points);
            if ($distances === null) {
                return ['matrix' => $this->straight->build($points), 'source' => 'straight'];
            }
            Cache::put($key, $distances, now()->addDay());
        }

        $straight = null;
        $matrix = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $m = $distances[$i][$j] ?? null;
                if ($m === null) { // no road found between the two: the straight line, doubled
                    $straight ??= $this->straight->build($points);
                    $m = $straight[$i][$j]['distance_m'] * 2;
                }
                $matrix[$i][$j] = ['distance_m' => (float) $m, 'duration_min' => $m / 1000 / self::SPEED_KMH * 60];
            }
        }
        return ['matrix' => $matrix, 'source' => 'road'];
    }

    /** @return array<int, array<int, float|null>>|null metres [from][to], null when the service fails */
    private function fetch(array $points): ?array
    {
        $n = count($points);
        $rows = max(1, intdiv(self::MAX_CELLS_PER_REQUEST, $n));
        $locations = array_map(fn ($p) => [$p['lng'], $p['lat']], $points);
        $distances = [];
        for ($from = 0; $from < $n; $from += $rows) {
            try {
                $response = Http::timeout(20)->acceptJson()
                    ->withHeaders(['Authorization' => (string) config('services.heigit.key')])
                    ->post($this->url(), [
                        'locations' => $locations, 'metrics' => ['distance'], 'units' => 'm',
                        'sources' => range($from, min($n, $from + $rows) - 1), 'destinations' => range(0, $n - 1),
                    ]);
            } catch (\Throwable $e) {
                Log::warning('[ROAD MATRIX] request failed, using straight lines', ['points' => $n, 'error' => $e->getMessage()]);
                return null;
            }
            $block = $response->ok() ? $response->json('distances') : null;
            if (!is_array($block)) {
                Log::warning('[ROAD MATRIX] no distances, using straight lines', ['points' => $n, 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 200)]);
                return null;
            }
            foreach (array_values($block) as $k => $row) {
                $distances[$from + $k] = array_map(fn ($v) => is_numeric($v) ? (float) $v : null, (array) $row);
            }
        }
        return $distances;
    }

    private function url(): string
    {
        // The matrix endpoint next to the directions one, same profile
        return (string) preg_replace('#/directions/#', '/matrix/', (string) config('services.heigit.directions_url'));
    }
}
