<?php

namespace App\Jobs;

use App\Services\Intake\IntakeEngine;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The bot's answer for a merchant without a reply delay: right after the HTTP response
 * (ProcessIntake::dispatchAfterResponse), so Meta gets its 200 at once and the customer does not
 * wait for the next queue run. With a delay, SendIntakeReply delivers it instead.
 */
class ProcessIntake
{
    use Dispatchable;

    public function __construct(public readonly int $intakeId) {}

    public function handle(IntakeEngine $engine): void
    {
        try {
            $engine->processDue($this->intakeId);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
