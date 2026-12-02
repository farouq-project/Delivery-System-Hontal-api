<?php

namespace App\Observers;

use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use App\Services\WhatsApp\OrderNotifier;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp order notifications. Reacts only when the status column really changed, and
 * hands off after the surrounding transaction commits; if the status changed again by then
 * (e.g. assigned and unassigned in one request) nothing is sent.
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
        $status  = $order->status;

        DB::afterCommit(function () use ($orderId, $status) {
            try {
                $fresh = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($orderId);
                if ($fresh && $fresh->status === $status) {
                    app(OrderNotifier::class)->notify($fresh, self::EVENTS[$status]);
                }
            } catch (\Throwable $e) {
                report($e); // a WhatsApp problem must never break the status change
            }
        });
    }
}
