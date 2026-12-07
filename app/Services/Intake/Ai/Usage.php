<?php

namespace App\Services\Intake\Ai;

/** Tokens and cost of one AI call */
final class Usage
{
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly int $inputTokens = 0,
        public readonly int $cachedTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $reasoningTokens = 0,
        public readonly float $costUsd = 0.0,
        public readonly int $durationMs = 0,
    ) {}

    /** USD for the tokens at the configured price per 1M (cached input is billed at its own rate) */
    public static function cost(string $model, int $input, int $cached, int $output): float
    {
        $prices = config("intake.ai.prices.{$model}") ?? config('intake.ai.prices.gpt-5-mini');
        return round((($input - $cached) * $prices['input'] + $cached * $prices['cached'] + $output * $prices['output']) / 1_000_000, 6);
    }
}
