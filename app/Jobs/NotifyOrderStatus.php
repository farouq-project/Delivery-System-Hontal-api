<?php

namespace App\Jobs;

use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use App\Services\WhatsApp\OrderNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends the WhatsApp notification for an order's new status, on the WhatsApp queue.
 *
 * Running from the queue (not inside the status change) means work done right after the
 * change is in place, e.g. the route stop the orders page adds after assigning a driver,
 * which the arrival estimate needs. If the status changed again meanwhile, nothing is sent.
 */
class NotifyOrderStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $orderId, public readonly string $status)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(OrderNotifier $notifier): void
    {
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($this->orderId);
        if ($order && $order->status === $this->status) {
            $notifier->notify($order, $this->status); // one message per order and event, however often this runs
        }
    }
}
