<?php

namespace App\Jobs;

use App\Services\BotTraining\ShadowMode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Shadow mode: drafts the bot's reply to one customer message and stores it. Never sends anything. */
class DraftShadowReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $messageId)
    {
        $this->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
    }

    public function handle(ShadowMode $shadow): void
    {
        $shadow->draft($this->messageId);
    }
}
