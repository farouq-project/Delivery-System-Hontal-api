<?php

namespace App\Services\Orders;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\User;
use App\Services\Billing\OrderFulfilment;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * "Berangkat": the driver left with a klotter (one load: the orders given to the driver in the same minute, as on the
 * klotter page). Its orders go from "Ditugaskan" to "Sedang diantar" (in_progress, with the time in picked_up_at),
 * set by the driver only, never by the admin: the driver taps "Berangkat", or finishes (delivered / failed) one of the
 * klotter's stops, which means they have left. Once departed, an order's driver can no longer be taken back.
 *
 * Only for merchants on 5% of every delivery order; the old rule keeps "Ditugaskan" until delivered, as before.
 */
class KlotterDeparture
{
    public function __construct(private readonly OrderService $orders) {}

    public static function enabled(int $merchantId): bool
    {
        return OrderFulfilment::onAllDeliveryRule($merchantId);
    }

    /** The driver's next klotter that has not left yet (the oldest assignment minute), today */
    public static function nextKlotter(Driver $driver): Collection
    {
        $waiting = DeliveryOrder::withoutGlobalScopes()->where('driver_id', $driver->id)->where('status', 'assigned')
            ->whereNull('deleted_at')->whereDate('requested_delivery_date', today())->whereNotNull('assigned_at')
            ->orderBy('assigned_at')->orderBy('route_sequence')->get();
        if ($waiting->isEmpty()) {
            return $waiting;
        }
        $minute = self::minute($waiting->first()->assigned_at);

        return $waiting->filter(fn (DeliveryOrder $o) => self::minute($o->assigned_at) === $minute)->values();
    }

    /** The other orders of the same klotter that are still waiting */
    public static function klotterOf(DeliveryOrder $order): Collection
    {
        if (!$order->driver_id || !$order->assigned_at) {
            return collect();
        }
        $minute = self::minute($order->assigned_at);

        return DeliveryOrder::withoutGlobalScopes()->where('driver_id', $order->driver_id)->where('status', 'assigned')->whereNull('deleted_at')
            ->where('id', '!=', $order->id)->whereBetween('assigned_at', [$minute, CarbonImmutable::parse($minute)->addSeconds(59)->toDateTimeString()])
            ->get();
    }

    /** @return int how many orders left */
    public function depart(Collection $orders, User $user, string $how): int
    {
        $n = 0;
        foreach ($orders as $o) {
            if ($o->status !== 'assigned') {
                continue;
            }
            $this->orders->transition($o, 'in_progress', $user, ['notes' => $how]);
            $o->forceFill(['picked_up_at' => now()])->save();
            $n++;
        }

        return $n;
    }

    /** A stop delivered or failed: the driver has left with that klotter, so its other orders are on the way too */
    public function afterStopFinished(DeliveryOrder $order, User $user): void
    {
        if (self::enabled((int) $order->merchant_id)) {
            $this->depart(self::klotterOf($order), $user, 'Berangkat (otomatis: driver menyelesaikan pengantaran pertama di klotter ini)');
        }
    }

    private static function minute($at): string
    {
        return CarbonImmutable::parse($at)->format('Y-m-d H:i:00');
    }
}
