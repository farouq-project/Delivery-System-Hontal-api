<?php

namespace App\Jobs;

use App\Services\Intake\IntakeEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A customer's message nobody took up within the merchant's minutes (no "Start order", no reply
 * from the admin): the bot may start by itself (IntakeEngine::autoStart decides).
 */
class AutoStartIntake implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public readonly int $messageId)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
    }

    public function handle(IntakeEngine $engine): void
    {
        $engine->autoStart($this->messageId);
    }
}
