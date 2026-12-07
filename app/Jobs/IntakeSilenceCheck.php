<?php

namespace App\Jobs;

use App\Services\Intake\IntakeEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One hour without an answer: a reminder; six hours: the chat order expires (see IntakeEngine::silence) */
class IntakeSilenceCheck implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $intakeId, public readonly string $what, public readonly int $since)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
    }

    public function handle(IntakeEngine $engine): void
    {
        $engine->silence($this->intakeId, $this->what, $this->since);
    }
}
