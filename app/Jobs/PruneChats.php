<?php

namespace App\Jobs;

use App\Services\ChatData\ChatRetention;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Deletes a merchant's chats older than its retention. Started from the WhatsApp webhook at most
 * once a day per merchant (the scheduler is not used), on the WhatsApp queue.
 */
class PruneChats implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $merchantId)
    {
        $this->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
    }

    /** Queues the daily prune for this merchant unless it ran in the last 24 hours */
    public static function daily(int $merchantId): void
    {
        if (Cache::add("chat-prune:{$merchantId}", 1, now()->addDay())) {
            static::dispatch($merchantId);
        }
    }

    public function handle(ChatRetention $retention): void
    {
        $retention->prune($this->merchantId);
    }
}
