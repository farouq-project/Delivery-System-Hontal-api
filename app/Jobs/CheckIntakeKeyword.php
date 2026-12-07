<?php

namespace App\Jobs;

use App\Services\Intake\IntakeEngine;
use Illuminate\Foundation\Bus\Dispatchable;

/** A customer message with an order word: the model decides whether to start a chat order (after the response) */
class CheckIntakeKeyword
{
    use Dispatchable;

    public function __construct(public readonly int $messageId) {}

    public function handle(IntakeEngine $engine): void
    {
        try {
            $engine->keywordCandidate($this->messageId);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
