<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeliveryOrder;
use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Services\WhatsApp\AssignmentEta;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TrackingController extends Controller
{
    /** Used until a merchant has enough history to measure its own pace. */
    private const DEFAULT_MINUTES_PER_STOP = 12;

    /** Order→delivered times longer than this are late status updates, not real trips. */
    private const MAX_TRIP_MINUTES = 12 * 60;

    private const CACHE_SECONDS = 6 * 3600;

    public function show(string $token): JsonResponse
    {
        $found = $this->visibleOrder($token, ['merchant', 'driver', 'depot']);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        [$order, $settings] = $found;

        // Backend uses 'in_transit'; tracking page expects 'in_progress'
        $status = $order->status === 'in_transit' ? 'in_progress' : $order->status;

        // Driver name + location (only when merchant has driver_location_visible enabled)
        $driverName = null;
        $driverLat  = null;
        $driverLng  = null;
        if ($order->driver && ($settings === null || $settings->driver_location_visible)) {
            $driverName = $order->driver->driver_name;
            $driverLat  = $order->driver->current_lat;
            $driverLng  = $order->driver->current_lng;
        }

        // Depot info — only for Kirim orders; used by the tracking map to show the pickup origin
        $depotName = null;
        $depotLat  = null;
        $depotLng  = null;
        if ($order->delivery_type === 'hontal_kirim' && $order->depot) {
            $depotName = $order->depot->name;
            $depotLat  = $order->depot->latitude;
            $depotLng  = $order->depot->longitude;
        }

        // ── Part 6: Predicted delivery time ──────────────────────────────────
        $timezone = $order->merchant?->timezone ?? 'Asia/Jakarta';
        [$predictedAt, $predictionSource, $stopsBefore] = $this->computePrediction($order, $settings, $timezone);

        // On the way with a driver: the same estimate as the WhatsApp notifications. Live GPS gives
        // a clock time; without it, merchants using WhatsApp see the notification's fallback minutes
        // (counted from the assignment) instead of a precise-looking time. The last GPS time shows
        // whether the driver's location is live.
        $etaMinutes = null;
        $locationAt = null;
        $locationLive = null;
        if ($order->driver && in_array($order->status, ['assigned', 'in_progress'], true)) {
            $locationAt = $order->driver->last_seen;
            $locationLive = $locationAt !== null && $locationAt->gt(now()->subMinutes((int) config('whatsapp.position_max_age_minutes', 15)));
            $waSettings = TenantWaSetting::forMerchant((int) $order->merchant_id);
            $estimate = app(AssignmentEta::class)->estimate($order, $waSettings);
            if ($estimate !== null) {
                $predictedAt = CarbonImmutable::now($timezone)->addMinutes(AssignmentEta::roundToFive($estimate));
                $predictionSource = 'live_gps';
            } elseif ($waSettings->enabled) {
                $elapsed = $order->assigned_at ? (int) abs($order->assigned_at->diffInMinutes(now())) : 0;
                $etaMinutes = AssignmentEta::roundToFive(max(5, ($waSettings->eta_fallback_minutes ?: 60) - $elapsed));
                $predictedAt = null;
                $predictionSource = 'fallback';
            }
        }
        $showDriver = $driverName !== null; // the merchant shows the driver's name and location

        return response()->json([
            'data' => [
                'order_number'            => $order->order_number,
                'customer_name'           => $order->customer_name,
                'status'                  => $status,
                'merchant_name'           => $order->merchant?->company_name,
                'estimated_arrival'       => $order->requested_delivery_date?->format('Y-m-d'),
                'driver_name'             => $driverName,
                'notes'                   => $order->delivery_notes,
                'predicted_delivery_time' => $predictedAt
                    ? $predictedAt->setTimezone($timezone)->toIso8601String()
                    : null,
                'prediction_source'       => $predictionSource,
                'stops_before'            => $stopsBefore,
                'eta_minutes'             => $etaMinutes, // fallback estimate when there is no live GPS
                'driver_location_at'      => $showDriver && $locationAt ? $locationAt->copy()->setTimezone($timezone)->toIso8601String() : null,
                'driver_location_live'    => $showDriver ? $locationLive : null,
                'timezone'                => $timezone,
                // Map coordinates
                'delivery_latitude'       => $order->delivery_latitude,
                'delivery_longitude'      => $order->delivery_longitude,
                'driver_lat'              => $driverLat,
                'driver_lng'              => $driverLng,
                // Kirim-specific: pickup depot origin
                'is_kirim'                => $order->delivery_type === 'hontal_kirim',
                'depot_name'              => $depotName,
                'depot_latitude'          => $depotLat,
                'depot_longitude'         => $depotLng,
            ],
        ]);
    }

    /**
     * For link previews (Open Graph) of the tracking page: the order number and the merchant's
     * name only, never customer details. Same visibility rules as the tracking page itself.
     */
    public function meta(string $token): JsonResponse
    {
        $found = $this->visibleOrder($token, ['merchant']);
        if ($found instanceof JsonResponse) {
            return $found;
        }
        [$order] = $found;

        return response()->json(['data' => [
            'order_number'  => $order->order_number,
            'merchant_name' => $order->merchant?->company_name,
        ]]);
    }

    /**
     * The order behind a tracking link, with the merchant's settings, or the 404 the page shows:
     * unknown link, public tracking switched off, or expired after completion.
     *
     * @return array{0: DeliveryOrder, 1: ?MerchantSetting}|JsonResponse
     */
    private function visibleOrder(string $token, array $with): array|JsonResponse
    {
        // Random tracking token; the older ULID links work while tracking.allow_ulid_links is on
        $find = fn (string $column) => DeliveryOrder::withoutGlobalScope(MerchantScope::class)
            ->with($with)
            ->where($column, $token)
            ->first();
        $order = $find('tracking_token');
        if (!$order && config('tracking.allow_ulid_links')) {
            $order = $find('ulid');
        }

        if (! $order) {
            return response()->json(['message' => 'Tracking information not found.'], 404);
        }

        $settings = MerchantSetting::where('merchant_id', $order->merchant_id)->first();

        if ($settings && ! $settings->public_tracking_enabled) {
            return response()->json(['message' => 'Tracking is not available for this order.'], 404);
        }

        // Check expiry for completed orders
        if ($settings?->tracking_expiry_hours && in_array($order->status, ['delivered', 'failed'])) {
            $completedAt = $order->delivered_at ?? $order->failed_at ?? $order->updated_at;
            if ($completedAt && now()->isAfter($completedAt->addHours($settings->tracking_expiry_hours))) {
                return response()->json(['message' => 'Tracking link has expired.'], 404);
            }
        }

        return [$order, $settings];
    }

    /**
     * When the order should arrive. Returns [time, source, stops_before].
     *
     * - On a driver's route: now + (undelivered stops before it + 1) × the merchant's minutes per stop.
     * - Not routed yet: the typical order→delivery time (median, ignoring late status updates),
     *   counted from when it was ordered — or from the start of the requested day for advance orders.
     *   If that time has already passed there is no honest estimate, so none is given.
     */
    private function computePrediction(DeliveryOrder $order, ?MerchantSetting $settings, string $tz): array
    {
        if (in_array($order->status, ['delivered', 'failed', 'cancelled'])) {
            return [null, null, null];
        }

        $now = CarbonImmutable::now($tz);

        // 1. On a driver's route
        $stop = DB::table('route_stops as rs')
            ->join('route_assignments as ra', 'ra.id', '=', 'rs.route_assignment_id')
            ->join('routes as r', 'r.id', '=', 'rs.route_id')
            ->where('rs.order_id', $order->id)
            ->whereNotNull('ra.driver_id')
            ->orderByDesc('rs.id')
            ->first(['rs.route_assignment_id', 'rs.stop_sequence', 'r.route_date']);

        if ($stop) {
            $before = DB::table('route_stops as rs')
                ->join('delivery_orders as o', 'o.id', '=', 'rs.order_id')
                ->where('rs.route_assignment_id', $stop->route_assignment_id)
                ->where('rs.stop_sequence', '<', $stop->stop_sequence)
                ->whereNotIn('o.status', ['delivered', 'failed', 'cancelled'])
                ->count();

            $start = $this->workdayStart(substr((string) $stop->route_date, 0, 10), $settings, $tz);
            $from  = $start->greaterThan($now) ? $start : $now;

            return [
                $from->addMinutes(($before + 1) * $this->minutesPerStop($order->merchant_id)),
                'route',
                $before,
            ];
        }

        // 2. Not on a route yet
        $createdAt = $order->order_created_at ?? $order->created_at;
        if (! $createdAt) {
            return [null, null, null];
        }
        $from = CarbonImmutable::instance($createdAt)->setTimezone($tz);

        $requested = $order->requested_delivery_date?->format('Y-m-d');
        if ($requested && $requested > $from->toDateString()) {
            $from = $this->workdayStart($requested, $settings, $tz);
        }

        [$minutes, $source] = $this->typicalTripMinutes($order);
        if ($minutes === null) {
            return [null, null, null];
        }

        $predicted = $from->addMinutes((int) round($minutes));

        return $predicted->lessThan($now) ? [null, null, null] : [$predicted, $source, null];
    }

    /** The customer's own median trip time (3+ clean deliveries), else the merchant's over 90 days. */
    private function typicalTripMinutes(DeliveryOrder $order): array
    {
        if ($order->customer_id) {
            $own = $this->tripMinutes(
                DB::table('delivery_orders')
                    ->where('merchant_id', $order->merchant_id)
                    ->where('customer_id', $order->customer_id)
                    ->orderByDesc('delivered_at')
                    ->limit(20)
            );
            if (count($own) >= 3) {
                return [$this->median($own), 'customer_history'];
            }
        }

        $merchant = Cache::remember("tracking:trip-minutes:{$order->merchant_id}", self::CACHE_SECONDS, function () use ($order) {
            $trips = $this->tripMinutes(
                DB::table('delivery_orders')
                    ->where('merchant_id', $order->merchant_id)
                    ->where('created_at', '>=', now()->subDays(90))
            );
            return $trips ? $this->median($trips) : null;
        });

        return $merchant !== null ? [$merchant, 'merchant_average'] : [null, null];
    }

    /** Order→delivered minutes of delivered orders, leaving out late status updates. */
    private function tripMinutes(\Illuminate\Database\Query\Builder $query): array
    {
        $rows = $query->where('status', 'delivered')
            ->whereNotNull('order_created_at')
            ->whereNotNull('delivered_at')
            ->whereNull('deleted_at')
            ->get(['order_created_at', 'delivered_at']);

        $minutes = [];
        foreach ($rows as $row) {
            $m = (strtotime($row->delivered_at) - strtotime($row->order_created_at)) / 60;
            if ($m > 0 && $m <= self::MAX_TRIP_MINUTES) {
                $minutes[] = $m;
            }
        }
        return $minutes;
    }

    /**
     * Median minutes between a driver's consecutive deliveries over the last 30 days.
     * Gaps under a minute (several orders marked delivered at once) and over 90 minutes
     * (breaks, end-of-day updates) say nothing about the pace, so they are left out.
     */
    private function minutesPerStop(int $merchantId): int
    {
        return Cache::remember("tracking:minutes-per-stop:{$merchantId}", self::CACHE_SECONDS, function () use ($merchantId) {
            $rows = DB::table('delivery_orders')
                ->where('merchant_id', $merchantId)
                ->where('status', 'delivered')
                ->whereNotNull('driver_id')
                ->whereNotNull('delivered_at')
                ->whereNull('deleted_at')
                ->where('delivered_at', '>=', now()->subDays(30))
                ->orderBy('driver_id')
                ->orderBy('delivered_at')
                ->get(['driver_id', 'delivered_at']);

            $gaps = [];
            $prev = null;
            foreach ($rows as $row) {
                if ($prev && (int) $prev->driver_id === (int) $row->driver_id
                    && substr($prev->delivered_at, 0, 10) === substr($row->delivered_at, 0, 10)) {
                    $gap = (strtotime($row->delivered_at) - strtotime($prev->delivered_at)) / 60;
                    if ($gap >= 1 && $gap <= 90) {
                        $gaps[] = $gap;
                    }
                }
                $prev = $row;
            }

            return count($gaps) >= 30
                ? (int) min(30, max(5, round($this->median($gaps))))
                : self::DEFAULT_MINUTES_PER_STOP;
        });
    }

    /** The requested day at the merchant's working-hours start (07:00 when not set). */
    private function workdayStart(string $date, ?MerchantSetting $settings, string $tz): CarbonImmutable
    {
        $time = substr((string) ($settings?->working_hours_start ?: '07:00'), 0, 5);
        return CarbonImmutable::parse("{$date} {$time}", $tz);
    }

    private function median(array $values): float
    {
        sort($values);
        $n   = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
