<?php

namespace App\Services\WhatsApp;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use Illuminate\Support\Facades\DB;

/**
 * Minutes until the driver reaches an order, for the "driver assigned" message.
 *
 * From the driver's last GPS position through each undelivered stop before this order on
 * today's route, then to the order: road distance at the merchant's average speed plus the
 * merchant's handover minutes at every earlier stop. Without a reliable estimate (no recent
 * position, missing coordinates, an order whose place in the driver's day is unknown) the
 * merchant's fallback minutes are used. Always rounded to the nearest 5 minutes.
 */
class AssignmentEta
{
    /** Longer than this is not a delivery estimate any more */
    private const MAX_MINUTES = 600;

    public function minutes(DeliveryOrder $order, TenantWaSetting $settings): int
    {
        $estimate = $this->estimate($order, $settings);
        return self::roundToFive($estimate ?? ($settings->eta_fallback_minutes ?: config('whatsapp.default_eta_fallback_minutes', 60)));
    }

    public static function roundToFive(float $minutes): int
    {
        return max(5, (int) (round($minutes / 5) * 5));
    }

    /** Unrounded minutes, or null when there is no reliable estimate. */
    public function estimate(DeliveryOrder $order, TenantWaSetting $settings): ?float
    {
        if (!$order->driver_id || $order->delivery_latitude === null || $order->delivery_longitude === null) {
            return null;
        }
        $driver = Driver::withoutGlobalScope(MerchantScope::class)->find($order->driver_id);
        $maxAge = (int) config('whatsapp.position_max_age_minutes', 15);
        if (!$driver || $driver->current_lat === null || $driver->current_lng === null
            || !$driver->last_seen || $driver->last_seen->lt(now()->subMinutes($maxAge))) {
            return null;
        }

        $stopsBefore = $this->stopsBefore($order, $driver);
        if ($stopsBefore === null) {
            return null;
        }

        $speed   = $settings->avg_speed_kmh ?: (int) config('whatsapp.default_speed_kmh', 20);
        $from    = [(float) $driver->current_lat, (float) $driver->current_lng];
        $minutes = 0.0;
        foreach ([...$stopsBefore, [(float) $order->delivery_latitude, (float) $order->delivery_longitude]] as $point) {
            $minutes += ArrivalWatcher::minutes($from, $point, $speed);
            $from = $point;
        }
        $minutes += count($stopsBefore) * ($settings->stop_minutes ?? (int) config('whatsapp.default_stop_minutes', 3));

        return $minutes <= self::MAX_MINUTES ? $minutes : null;
    }

    /**
     * Coordinates of the stops the driver still makes before this order, in route order.
     * Null when that is unknown: the order is not on the driver's route for today while the
     * driver has other open orders, or an earlier stop has no coordinates.
     */
    private function stopsBefore(DeliveryOrder $order, Driver $driver): ?array
    {
        $stop = DB::table('route_stops as rs')
            ->join('route_assignments as ra', 'ra.id', '=', 'rs.route_assignment_id')
            ->join('routes as r', 'r.id', '=', 'rs.route_id')
            ->where('rs.order_id', $order->id)
            ->where('ra.driver_id', $driver->id)
            ->whereDate('r.route_date', today())
            ->orderByDesc('rs.id')
            ->first(['rs.route_assignment_id', 'rs.stop_sequence']);

        if (!$stop) {
            // Not on today's route: a direct trip is only certain when this is the driver's one open order
            $otherOpen = DeliveryOrder::withoutGlobalScope(MerchantScope::class)
                ->where('driver_id', $driver->id)
                ->whereIn('status', ['assigned', 'in_progress'])
                ->whereKeyNot($order->id)
                ->exists();
            return $otherOpen ? null : [];
        }

        $before = DB::table('route_stops as rs')
            ->join('delivery_orders as o', 'o.id', '=', 'rs.order_id')
            ->where('rs.route_assignment_id', $stop->route_assignment_id)
            ->where('rs.stop_sequence', '<', $stop->stop_sequence)
            ->whereIn('o.status', ['assigned', 'in_progress'])
            ->whereNull('o.deleted_at')
            ->orderBy('rs.stop_sequence')
            ->get(['o.delivery_latitude', 'o.delivery_longitude']);

        if ($before->contains(fn ($o) => $o->delivery_latitude === null || $o->delivery_longitude === null)) {
            return null;
        }
        return $before->map(fn ($o) => [(float) $o->delivery_latitude, (float) $o->delivery_longitude])->all();
    }
}
