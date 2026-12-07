<?php

namespace App\Services\Intake\Ai;

use RuntimeException;

/** The AI call failed (unreachable, refused, or no valid answer). Usage is kept when tokens were billed. */
class AiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?Usage $usage = null)
    {
        parent::__construct($message);
    }
}
