<?php

namespace App\Observers;

use App\Jobs\NotifyOrderStatus;
use App\Models\DeliveryOrder;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp order notifications. Reacts only when the status column really changed, and
 * queues NotifyOrderStatus after the surrounding transaction commits (a rollback queues
 * nothing). The job checks the status again before anything is sent.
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
        if (!$order->wasChanged('status') || !isset(self::EVENTS[$order->status]) || $order->delivery_type === 'hontal_kirim') {
            return;
        }
        $orderId = $order->id;
        $event   = self::EVENTS[$order->status];

        DB::afterCommit(function () use ($orderId, $event) {
            try {
                NotifyOrderStatus::dispatch($orderId, $event);
            } catch (\Throwable $e) {
                report($e); // a WhatsApp problem must never break the status change
            }
        });
    }
}
