<?php

namespace App\Jobs;

use App\Services\WhatsApp\UnknownMessageReminders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** A push reminder to the admins: a message the bot could not answer is still waiting (see UnknownMessageReminders) */
class RemindUnknownMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $messageId, public readonly int $minutes)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
    }

    public function handle(UnknownMessageReminders $reminders): void
    {
        $reminders->remind($this->messageId, $this->minutes);
    }
}
