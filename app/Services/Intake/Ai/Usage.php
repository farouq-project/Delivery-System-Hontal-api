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

    /**
     * USD for the tokens at the configured price per 1M (cached input is billed at its own rate).
     * Looked up in the price list directly: names like "gpt-5.4-mini" hold dots, which config()'s
     * dot notation would read as nesting. A dated snapshot ("…-2026-03-17") uses its model's price.
     */
    public static function cost(string $model, int $input, int $cached, int $output): float
    {
        $list = (array) config('intake.ai.prices', []);
        $prices = $list[$model] ?? $list[preg_replace('/-\d{4}-\d{2}-\d{2}$/', '', $model)] ?? $list['gpt-5-mini'];
        return round((($input - $cached) * $prices['input'] + $cached * $prices['cached'] + $output * $prices['output']) / 1_000_000, 6);
    }
}
