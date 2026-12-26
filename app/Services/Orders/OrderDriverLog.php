<?php

namespace App\Services\Orders;

use App\Models\DeliveryOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Every time an order is given to a driver or taken back: who, when, and the driver before (order_driver_events).
 * Model saves are logged by OrderDriverObserver; the few bulk updates (resetting a route, removing a stop, Hontal Kirim
 * dispatch) call assignedMany() / releasedMany() themselves. Logging never blocks the change it records.
 */
class OrderDriverLog
{
    public static function record(int $merchantId, int $orderId, ?int $driverId, ?int $previousDriverId, string $source = 'order'): void
    {
        if ($driverId === $previousDriverId) {
            return;
        }
        try {
            DB::table('order_driver_events')->insert([
                'merchant_id' => $merchantId, 'order_id' => $orderId, 'action' => $driverId ? 'assigned' : 'released',
                'driver_id' => $driverId, 'previous_driver_id' => $previousDriverId, 'source' => $source,
                'user_id' => Auth::id(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Before a bulk update that takes these orders from their drivers */
    public static function releasedMany(iterable $orders, string $source): void
    {
        foreach ($orders as $o) {
            if ($o->driver_id) {
                self::record((int) $o->merchant_id, (int) $o->id, null, (int) $o->driver_id, $source);
            }
        }
    }

    /** After a bulk update that gave these orders (as they were before) to $driverId */
    public static function assignedMany(iterable $orders, int $driverId, string $source): void
    {
        foreach ($orders as $o) {
            self::record((int) $o->merchant_id, (int) $o->id, $driverId, $o->driver_id ? (int) $o->driver_id : null, $source);
        }
    }

    /**
     * Whether each order ever had a driver, and its history: the logged events, the driver it still has, and older
     * orders whose status history says they were assigned (that history has no time or driver).
     *
     * @param  list<int>  $orderIds
     * @return array<int, array{had_driver: bool, current_driver: ?string, drivers: list<string>, events: list<array>, legacy_assigned: bool}>
     */
    public static function history(array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }
        $events = DB::table('order_driver_events as e')
            ->leftJoin('drivers as d', 'd.id', '=', 'e.driver_id')
            ->leftJoin('drivers as p', 'p.id', '=', 'e.previous_driver_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->whereIn('e.order_id', $orderIds)->orderBy('e.id')
            ->get(['e.order_id', 'e.action', 'e.source', 'e.created_at', 'd.driver_name as driver', 'p.driver_name as previous_driver', 'u.name as user'])
            ->groupBy('order_id');
        $current = DB::table('delivery_orders as o')->join('drivers as d', 'd.id', '=', 'o.driver_id')
            ->whereIn('o.id', $orderIds)->pluck('d.driver_name', 'o.id');
        $legacy = DB::table('order_status_histories')->whereIn('order_id', $orderIds)->where('to_status', 'assigned')
            ->distinct()->pluck('order_id')->flip();

        $out = [];
        foreach ($orderIds as $id) {
            $list = ($events[$id] ?? collect())->map(fn ($e) => [
                'action' => $e->action, 'driver' => $e->driver, 'previous_driver' => $e->previous_driver, 'source' => $e->source,
                'user' => $e->user, 'at' => $e->created_at ? CarbonImmutable::parse($e->created_at, config('app.timezone'))->toIso8601String() : null,
            ])->values()->all();
            $drivers = collect($list)->flatMap(fn ($e) => [$e['driver'], $e['previous_driver']])->push($current[$id] ?? null)->filter()->unique()->values()->all();
            $out[$id] = [
                'had_driver' => $list !== [] || isset($current[$id]) || isset($legacy[$id]),
                'current_driver' => $current[$id] ?? null,
                'drivers' => $drivers,
                'events' => $list,
                'legacy_assigned' => isset($legacy[$id]),
            ];
        }

        return $out;
    }
}
