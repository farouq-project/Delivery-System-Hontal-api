<?php

namespace App\Jobs;

use App\Services\Intake\IntakeEngine;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Reads the customer's new messages for a chat order and answers. Dispatched after the HTTP
 * response (ProcessIntake::dispatchAfterResponse), so Meta gets its 200 at once and the customer
 * does not wait for the next queue run.
 */
class ProcessIntake
{
    use Dispatchable;

    /** $nudge: ask the next question even without a new customer message (after an admin action) */
    public function __construct(public readonly int $intakeId, public readonly bool $nudge = false) {}

    public function handle(IntakeEngine $engine): void
    {
        try {
            $engine->process($this->intakeId, $this->nudge);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
