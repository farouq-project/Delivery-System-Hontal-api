<?php

namespace App\Jobs;

use App\Services\WhatsApp\UnansweredWatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs when a customer's message has waited the merchant's minutes: alerts once if still unanswered. */
class CheckUnansweredConversation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $conversationId, public readonly int $since)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(UnansweredWatcher $watcher): void
    {
        $watcher->check($this->conversationId, $this->since);
    }
}
