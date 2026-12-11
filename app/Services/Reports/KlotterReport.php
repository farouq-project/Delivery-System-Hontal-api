<?php

namespace App\Services\Reports;

use App\Models\DeliveryOrder;
use App\Models\MerchantSetting;
use App\Services\RoutingEngine\Preprocessing\RoadMatrix;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The klotter page for one day: each driver's orders in klotters (one load: the orders dispatched
 * in the same minute), with when each order was delivered and how long it took, each klotter's
 * total time, and how far the driver rode, for a fuel estimate.
 *
 * Times: a klotter starts when the first of its orders goes "on the way" (else at dispatch); an
 * order's duration runs from the delivery before it in that klotter (the first one from the
 * start), so the durations add up to the klotter's total.
 *
 * Distance: along the roads (the routing service's matrix, straight lines when unavailable),
 * depot → the stops in the order they were completed (stops still to do in their planned order)
 * → back to the depot, for every klotter. The GPS track recorded while the driver app was open is
 * shown beside it as a cross-check, with how much of the time it covers (no background GPS).
 */
class KlotterReport
{
    private const GPS_MAX_ACCURACY_M = 50;
    private const GPS_MIN_STEP_M = 15;      // GPS jitter while standing
    private const GPS_MAX_SPEED_KMH = 120;  // jumps faster than this are glitches

    public function __construct(private readonly RoadMatrix $roads) {}

    public function forDate(int $merchantId, string $date): array
    {
        $settings = MerchantSetting::where('merchant_id', $merchantId)->first();
        $orders = DeliveryOrder::with('driver:id,driver_name')
            ->where('merchant_id', $merchantId)
            ->where('requested_delivery_date', $date)
            ->whereNotNull('driver_id')
            ->orderBy('driver_id')->orderBy('route_sequence')->orderBy('order_created_at')
            ->get();
        $departures = DB::table('order_status_history')->whereIn('order_id', $orders->pluck('id'))->where('to_status', 'in_progress')
            ->groupBy('order_id')->selectRaw('order_id, MIN(created_at) as at')->pluck('at', 'order_id');
        $depot = $settings && $settings->depot_latitude !== null && $settings->depot_longitude !== null
            ? ['lat' => (float) $settings->depot_latitude, 'lng' => (float) $settings->depot_longitude] : null;
        $fuel = ['km_per_litre' => max(1.0, (float) ($settings->fuel_km_per_litre ?? 35)), 'price_per_litre' => (int) ($settings->fuel_price_per_litre ?? 10000)];

        return [
            'date'         => $date,
            'klotter_size' => $settings->klotter_size ?? 7,
            'fuel'         => $fuel,
            'drivers'      => $orders->groupBy('driver_id')
                ->map(fn (Collection $driverOrders) => $this->driver($merchantId, $driverOrders, $departures, $depot, $fuel))->values(),
        ];
    }

    private function driver(int $merchantId, Collection $orders, Collection $departures, ?array $depot, array $fuel): array
    {
        $driver = $orders->first()->driver;
        $dispatched = fn (DeliveryOrder $o) => $o->assigned_at ?? $o->order_created_at;
        $groups = $orders->sortBy(fn ($o) => $dispatched($o)?->timestamp ?? 0)->groupBy(fn ($o) => $dispatched($o)?->format('H:i') ?? '—')->values();

        // One road matrix for the day: 0 = depot, then every stop with a location
        $points = $depot ? [$depot] : [];
        $index = [];
        foreach ($orders as $o) {
            if ($depot && $o->delivery_latitude && $o->delivery_longitude) {
                $index[$o->id] = count($points);
                $points[] = ['lat' => (float) $o->delivery_latitude, 'lng' => (float) $o->delivery_longitude];
            }
        }
        ['matrix' => $matrix, 'source' => $source] = count($points) > 1 ? $this->roads->build($points) : ['matrix' => [], 'source' => null];

        $klotters = [];
        $metres = 0.0;
        $startedAt = $endedAt = null;
        foreach ($groups as $k => $group) {
            $completed = fn (DeliveryOrder $o) => $o->delivered_at ?? $o->failed_at;
            $done = $group->filter($completed)->sortBy(fn ($o) => $completed($o)->timestamp)->values();
            $departure = $group->map(fn ($o) => $departures[$o->id] ?? null)->filter()->min();
            $start = $departure ? Carbon::parse($departure) : $dispatched($group->first());
            // Durations in the order the stops were done: from the delivery before (the first from the start)
            $durations = [];
            $prev = $start;
            foreach ($done as $o) {
                $durations[$o->id] = $prev ? max(0, (int) round($prev->diffInSeconds($completed($o), true) / 60)) : null;
                $prev = $completed($o);
            }
            $finished = $done->isNotEmpty() && $done->count() === $group->count() ? $completed($done->last()) : null;
            $last = $done->isNotEmpty() ? $completed($done->last()) : null;

            // Depot → done stops (in the order done) → the rest (as planned) → depot
            $path = [...$done->pluck('id')->all(), ...$group->reject($completed)->pluck('id')->all()];
            $km = $this->pathMetres($path, $index, $matrix) / 1000;
            $metres += $km * 1000;
            $startedAt = $startedAt && $start ? min($startedAt, $start) : ($startedAt ?? $start);
            $endedAt = $last && (!$endedAt || $last->gt($endedAt)) ? $last : $endedAt;

            $klotters[] = [
                'klotter_number' => $k + 1,
                'dispatch_time'  => $dispatched($group->first())?->toISOString(),
                'started_at'     => $start?->toISOString(),
                'finished_at'    => $finished?->toISOString(),
                'total_minutes'  => $start && $last ? (int) round($start->diffInSeconds($last, true) / 60) : null,
                'distance_km'    => $matrix ? round($km, 1) : null,
                'orders'         => $group->values()->map(fn (DeliveryOrder $o) => $o->toArray() + [
                    'completed_at'     => $completed($o)?->toISOString(),
                    'duration_minutes' => $durations[$o->id] ?? null,
                ])->all(),
            ];
        }

        $delivered = $orders->where('status', 'delivered')->count();
        $km = $matrix ? round($metres / 1000, 1) : null;
        $litres = $km !== null ? $km / $fuel['km_per_litre'] : null;
        return [
            'driver_id'    => $driver?->id,
            'driver_name'  => $driver?->driver_name,
            'total_orders' => $orders->count(),
            'delivered'    => $delivered,
            'klotters'     => $klotters,
            'distance'     => [
                'km'                => $km,
                'source'            => $source, // road | straight (the routing service was not available)
                'located_stops'     => count($index),
                'litres'            => $litres !== null ? round($litres, 2) : null,
                'fuel_cost'         => $litres !== null ? (int) round($litres * $fuel['price_per_litre']) : null,
                'km_per_order'      => $km !== null && $orders->count() ? round($km / $orders->count(), 1) : null,
                'fuel_cost_per_order' => $litres !== null && $orders->count() ? (int) round($litres * $fuel['price_per_litre'] / $orders->count()) : null,
                'gps'               => $driver && $startedAt ? $this->gps($merchantId, (int) $driver->id, $startedAt, $endedAt ?? now()) : null,
            ],
        ];
    }

    /** Metres from the depot through the stops and back; stops without a location are skipped */
    private function pathMetres(array $orderIds, array $index, array $matrix): float
    {
        if (!$matrix) {
            return 0.0;
        }
        $total = 0.0;
        $prev = 0;
        foreach ($orderIds as $id) {
            if (isset($index[$id])) {
                $total += $matrix[$prev][$index[$id]]['distance_m'];
                $prev = $index[$id];
            }
        }
        return $prev === 0 ? 0.0 : $total + $matrix[$prev][0]['distance_m'];
    }

    /** The distance the driver app recorded between the first start and the last delivery, and the share of minutes it covers */
    private function gps(int $merchantId, int $driverId, Carbon $from, Carbon $to): ?array
    {
        if ($to->lte($from)) {
            return null;
        }
        $points = DB::table('driver_locations')->where('driver_id', $driverId)->where('merchant_id', $merchantId)
            ->whereBetween('recorded_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('accuracy_m')->orWhere('accuracy_m', '<=', self::GPS_MAX_ACCURACY_M))
            ->orderBy('recorded_at')->get(['latitude', 'longitude', 'recorded_at']);
        if ($points->count() < 2) {
            return ['km' => 0.0, 'coverage_pct' => 0, 'points' => $points->count()];
        }
        $metres = 0.0;
        $minutes = [];
        $prev = null;
        foreach ($points as $p) {
            $at = Carbon::parse($p->recorded_at);
            $minutes[$at->format('YmdHi')] = true;
            if ($prev) {
                $step = self::haversine((float) $prev->latitude, (float) $prev->longitude, (float) $p->latitude, (float) $p->longitude);
                $seconds = max(1, Carbon::parse($prev->recorded_at)->diffInSeconds($at, true));
                if ($step < self::GPS_MIN_STEP_M) {
                    continue; // standing still: wait for a real move from the same point
                }
                if ($step / $seconds * 3.6 > self::GPS_MAX_SPEED_KMH) {
                    continue; // a jump no vehicle makes: a glitch, never the next point to measure from
                }
                $metres += $step;
            }
            $prev = $p;
        }
        $span = max(1, (int) ceil($from->diffInSeconds($to, true) / 60));
        return ['km' => round($metres / 1000, 1), 'coverage_pct' => min(100, (int) round(count($minutes) / $span * 100)), 'points' => $points->count()];
    }

    private static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
