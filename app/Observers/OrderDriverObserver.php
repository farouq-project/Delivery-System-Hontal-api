<?php

namespace App\Observers;

use App\Models\DeliveryOrder;
use App\Services\Orders\OrderDriverLog;

/** Logs every model save that gives an order to a driver or takes it back (OrderDriverLog) */
class OrderDriverObserver
{
    public function created(DeliveryOrder $order): void
    {
        if ($order->driver_id) {
            OrderDriverLog::record((int) $order->merchant_id, (int) $order->id, (int) $order->driver_id, null);
        }
    }

    public function updated(DeliveryOrder $order): void
    {
        if ($order->wasChanged('driver_id')) {
            $before = $order->getOriginal('driver_id');
            OrderDriverLog::record((int) $order->merchant_id, (int) $order->id, $order->driver_id ? (int) $order->driver_id : null,
                $before ? (int) $before : null, $order->delivery_type === 'hontal_kirim' ? 'kirim' : 'order');
        }
    }
}
