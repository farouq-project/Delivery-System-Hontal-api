<?php

namespace Tests\Feature\WhatsApp;

use App\Services\Intake\Ai\AiException;
use App\Services\Intake\Ai\Extraction;
use App\Services\Intake\Ai\OrderExtractor;
use App\Services\Intake\Ai\Usage;

/** Scripted answers in place of the AI; every call is billed 1,000 input and 200 output tokens */
class FakeOrderExtractor implements OrderExtractor
{
    /** @var list<array|\Throwable> */
    private array $queue = [];

    /** @var list<array> the inputs the engine sent */
    public array $calls = [];

    public function will(array $fields): self
    {
        $this->queue[] = $fields;
        return $this;
    }

    public function fails(string $message = 'OpenAI error 500'): self
    {
        $this->queue[] = new AiException($message, new Usage('openai', 'gpt-5-mini', 100, 0, 0, 0, Usage::cost('gpt-5-mini', 100, 0, 0)));
        return $this;
    }

    public function name(): array
    {
        return ['openai', 'gpt-5-mini'];
    }

    public function extract(array $input): Extraction
    {
        $this->calls[] = $input;
        $next = array_shift($this->queue) ?? ['intent' => 'other'];
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return Extraction::fromArray($next + ['items' => []], new Usage('openai', 'gpt-5-mini', 1000, 0, 200, 100, Usage::cost('gpt-5-mini', 1000, 0, 200), 5));
    }
}
