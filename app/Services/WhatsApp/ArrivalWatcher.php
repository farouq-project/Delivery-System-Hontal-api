<?php

namespace App\Services\WhatsApp;

use App\Jobs\CheckDriverArrival;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Arriving soon": when a driver reports their position, estimate the minutes to their next
 * stop (straight-line distance × road factor at the merchant's average speed). At or under the
 * merchant's ETA minutes, the customer gets one message per order.
 */
class ArrivalWatcher
{
    /** Called on every driver location update; queues at most one check per driver per minute. */
    public function queueCheckFor(Driver $driver): void
    {
        $merchantId = (int) $driver->merchant_id;
        $enabled = Cache::remember("wa:arriving:{$merchantId}", 60, fn () => TenantWaSetting::forMerchant($merchantId)->allows('arriving'));
        if ($enabled && Cache::add("wa:arrival-check:{$driver->id}", 1, 60)) {
            CheckDriverArrival::dispatch($driver->id);
        }
    }

    public function check(int $driverId): ?WaMessage
    {
        $driver = Driver::withoutGlobalScope(MerchantScope::class)->find($driverId);
        if (!$driver || $driver->current_lat === null || $driver->current_lng === null) {
            return null;
        }
        $settings = TenantWaSetting::forMerchant((int) $driver->merchant_id);
        if (!$settings->allows('arriving')) {
            return null;
        }

        // The driver's next stop today: lowest stop number still on the way
        $next = DB::table('route_stops as rs')
            ->join('route_assignments as ra', 'ra.id', '=', 'rs.route_assignment_id')
            ->join('routes as r', 'r.id', '=', 'rs.route_id')
            ->join('delivery_orders as o', 'o.id', '=', 'rs.order_id')
            ->where('ra.driver_id', $driver->id)
            ->where('r.merchant_id', $driver->merchant_id)
            ->whereDate('r.route_date', today())
            ->whereIn('o.status', ['assigned', 'in_progress'])
            ->where('o.delivery_type', '<>', 'hontal_kirim')
            ->where('o.fulfilment', 'delivery')
            ->whereNull('o.deleted_at')
            ->orderBy('rs.stop_sequence')
            ->first(['o.id', 'o.delivery_latitude', 'o.delivery_longitude']);

        if (!$next || $next->delivery_latitude === null || $next->delivery_longitude === null) {
            return null;
        }

        $minutes = self::minutes(
            [(float) $driver->current_lat, (float) $driver->current_lng],
            [(float) $next->delivery_latitude, (float) $next->delivery_longitude],
            $settings->avg_speed_kmh ?: config('whatsapp.default_speed_kmh', 20),
        );
        if ($minutes > $settings->eta_minutes) {
            return null;
        }

        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($next->id);
        return $order ? app(OrderNotifier::class)->notify($order, 'arriving', ['eta_minutes' => max(1, (int) ceil($minutes))]) : null;
    }

    /** Minutes to cover the road distance between two points at the given average speed. */
    public static function minutes(array $from, array $to, int $speedKmh): float
    {
        $r = M_PI / 180;
        $h = sin(($to[0] - $from[0]) * $r / 2) ** 2 + cos($from[0] * $r) * cos($to[0] * $r) * sin(($to[1] - $from[1]) * $r / 2) ** 2;
        $meters = 2 * 6_371_000 * asin(min(1, sqrt($h))) * config('whatsapp.road_factor', 1.3);
        return $meters / (max(1, $speedKmh) * 1000 / 60);
    }
}
