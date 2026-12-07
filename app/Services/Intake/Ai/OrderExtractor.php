<?php

namespace App\Services\Intake\Ai;

/**
 * Reads a customer's chat messages into order details (see ExtractionPrompt for the fields).
 * One interface so the AI provider can be swapped; the provider never prices anything.
 */
interface OrderExtractor
{
    /**
     * @param array{
     *   shop: string, today: string, catalogue: list<array{id: int, name: string}>,
     *   draft: array, history: list<array{from: string, text: string}>, messages: list<string>
     * } $input
     * @throws AiException
     */
    public function extract(array $input): Extraction;

    /** provider/model label for the usage log */
    public function name(): array;
}
