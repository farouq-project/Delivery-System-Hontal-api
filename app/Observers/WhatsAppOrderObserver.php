<?php

namespace App\Observers;

use App\Jobs\NotifyOrderStatus;
use App\Models\DeliveryOrder;
use App\Models\TenantWaSetting;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp order notifications. Reacts only when the status column really changed, and
 * queues NotifyOrderStatus after the surrounding transaction commits (a rollback queues
 * nothing). The switches are read here, at the moment of the change: a change made while
 * WhatsApp (or that notification) is off is never sent, even if it is switched on before the
 * queue runs. The job checks the status and the delay again before anything is sent.
 *
 * Model events cover every non-Kirim status change: OrderService::transition() and the
 * routing re-optimise both save the model. Kirim dispatch uses a mass update, but Kirim
 * orders are excluded from notifications anyway.
 */
class WhatsAppOrderObserver
{
    private const EVENTS = ['assigned' => 'assigned', 'delivered' => 'delivered', 'failed' => 'failed'];

    public function updated(DeliveryOrder $order): void
    {
        if (!$order->wasChanged('status') || !isset(self::EVENTS[$order->status]) || $order->delivery_type === 'hontal_kirim'
            || $order->fulfilment === DeliveryOrder::FULFILMENT_PICKUP) { // a store pickup gets no delivery messages
            return;
        }
        $orderId    = $order->id;
        $event      = self::EVENTS[$order->status];
        $merchantId = (int) $order->merchant_id;
        $at         = now()->getTimestamp();

        DB::afterCommit(function () use ($orderId, $event, $merchantId, $at) {
            try {
                if (!TenantWaSetting::forMerchant($merchantId)->allows($event)) {
                    return; // off at the time of the change: nothing is queued, so nothing can go out later
                }
                NotifyOrderStatus::dispatch($orderId, $event, $at);
            } catch (\Throwable $e) {
                report($e); // a WhatsApp problem must never break the status change
            }
        });
    }
}
