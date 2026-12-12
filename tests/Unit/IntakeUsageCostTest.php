<?php

namespace Tests\Unit;

use App\Services\Intake\Ai\Usage;
use Tests\TestCase;

class IntakeUsageCostTest extends TestCase
{
    public function test_model_names_with_dots_and_dated_snapshots_use_their_own_price(): void
    {
        // 1M uncached input + 1M output at gpt-5.4-mini's price ($0.75 + $4.50), not gpt-5-mini's ($0.25 + $2.00)
        $this->assertEqualsWithDelta(5.25, Usage::cost('gpt-5.4-mini', 1_000_000, 0, 1_000_000), 0.0001);
        $this->assertEqualsWithDelta(5.25, Usage::cost('gpt-5.4-mini-2026-03-17', 1_000_000, 0, 1_000_000), 0.0001);
        // cached input at its own rate
        $this->assertEqualsWithDelta(0.075, Usage::cost('gpt-5.4-mini', 1_000_000, 1_000_000, 0), 0.0001);
        // an unknown model: gpt-5-mini's price, as before
        $this->assertEqualsWithDelta(2.25, Usage::cost('some-new-model', 1_000_000, 0, 1_000_000), 0.0001);
    }
}
