<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Services\Intake\Ai\AiException;
use App\Services\Intake\Ai\OpenAiExtractor;
use App\Services\Intake\IntakeSchedule;
use App\Services\Intake\QuickReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The OpenAI adapter, the plain yes/no reader and the delivery-day rule */
class IntakeAiTest extends TestCase
{
    use RefreshDatabase;

    private function input(): array
    {
        return ['shop' => 'Toko Segar', 'today' => 'Senin, 2026-12-07', 'catalogue' => [['id' => 7, 'name' => 'Aqua Galon 19L (galon)']],
                'draft' => (object) [], 'asked' => '-', 'history' => [], 'messages' => ['aqua glon 2 ya kak']];
    }

    public function test_it_asks_gpt5_mini_for_strict_json_with_low_reasoning_and_prices_the_tokens(): void
    {
        config(['intake.ai.api_key' => 'sk-test', 'intake.ai.model' => 'gpt-5-mini']);
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode([
                'intent' => 'order', 'items' => [['catalogue_id' => 7, 'text' => 'aqua glon', 'quantity' => 2, 'unit' => 'galon', 'action' => 'add']],
                'replace_items' => false, 'customer_name' => null, 'address_text' => null, 'delivery_date' => null, 'payment_method' => null,
                'notes' => null, 'salutation' => null, 'asks_if_bot' => false, 'wants_human' => false,
            ])], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 2000, 'completion_tokens' => 500, 'prompt_tokens_details' => ['cached_tokens' => 1000],
                        'completion_tokens_details' => ['reasoning_tokens' => 320]],
        ])]);

        $x = (new OpenAiExtractor())->extract($this->input());

        $this->assertSame('order', $x->intent);
        $this->assertSame([['catalogue_id' => 7, 'text' => 'aqua glon', 'quantity' => 2.0, 'unit' => 'galon', 'action' => 'add']], $x->items);
        $this->assertSame([2000, 1000, 500, 320], [$x->usage->inputTokens, $x->usage->cachedTokens, $x->usage->outputTokens, $x->usage->reasoningTokens]);
        $this->assertEqualsWithDelta((1000 * 0.25 + 1000 * 0.025 + 500 * 2.0) / 1_000_000, $x->usage->costUsd, 1e-9); // reasoning is in the output
        Http::assertSent(function (HttpRequest $r) {
            return $r->url() === 'https://api.openai.com/v1/chat/completions'
                && $r->hasHeader('Authorization', 'Bearer sk-test')
                && $r['model'] === 'gpt-5-mini' && $r['reasoning_effort'] === 'low'
                && $r['response_format']['type'] === 'json_schema' && $r['response_format']['json_schema']['strict'] === true
                && str_contains($r['messages'][1]['content'], "7: Aqua Galon 19L (galon)")
                && !str_contains(json_encode($r->data()), 'selling_price');
        });
    }

    public function test_errors_refusals_and_a_missing_key_are_ai_exceptions_with_the_billed_usage(): void
    {
        config(['intake.ai.api_key' => '']);
        try {
            (new OpenAiExtractor())->extract($this->input());
            $this->fail('expected an exception');
        } catch (AiException $e) {
            $this->assertStringContainsString('No OpenAI API key', $e->getMessage());
        }

        config(['intake.ai.api_key' => 'sk-test']);
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Rate limit']], 429)
            ->push(['choices' => [['message' => ['content' => null, 'refusal' => 'no'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 10]])
            ->push(['choices' => [['message' => ['content' => ''], 'finish_reason' => 'length']], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 4000]])]);
        foreach (['OpenAI error 429: Rate limit', 'The model refused', 'no valid JSON (finish reason: length)'] as $expected) {
            try {
                (new OpenAiExtractor())->extract($this->input());
                $this->fail('expected an exception');
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
                $this->assertNotNull($e->usage);
            }
        }
    }

    public function test_plain_yes_and_no_answers_are_read_without_the_ai(): void
    {
        foreach (['ya', 'iya kak', 'Iyaa betul kak 🙏', 'ok', 'sip', 'betul', 'sesuai', 'lanjut kak', 'boleh'] as $yes) {
            $this->assertTrue(QuickReply::yesNo($yes), $yes);
        }
        foreach (['tidak', 'gak kak', 'bukan', 'salah', 'belum'] as $no) {
            $this->assertFalse(QuickReply::yesNo($no), $no);
        }
        foreach (['ya tapi galonnya 3', 'iya besok aja', 'galon 2', 'bukan di situ, di jalan melati', ''] as $other) {
            $this->assertNull(QuickReply::yesNo($other), $other);
        }
    }

    public function test_the_next_delivery_day_follows_the_working_days_and_the_cutoff(): void
    {
        $m = Merchant::factory()->create();
        MerchantSetting::create(['merchant_id' => $m->id, 'working_days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], 'working_hours_end' => '17:00']);
        $at = fn (string $t) => IntakeSchedule::nextDeliveryDay($m->id, 'Asia/Jakarta', Carbon::parse($t, 'Asia/Jakarta'))->format('Y-m-d D');

        $this->assertSame('2026-12-07 Mon', $at('2026-12-07 15:59')); // before an hour to closing: today
        $this->assertSame('2026-12-08 Tue', $at('2026-12-07 16:00'));
        $this->assertSame('2026-12-14 Mon', $at('2026-12-12 16:30')); // Saturday evening: Sunday is off
        $this->assertSame('2026-12-14 Mon', $at('2026-12-13 09:00'));

        $this->travelTo(Carbon::parse('2026-12-07 10:00', 'Asia/Jakarta'));
        $this->assertTrue(IntakeSchedule::acceptable('2026-12-07', 'Asia/Jakarta'));
        $this->assertFalse(IntakeSchedule::acceptable('2026-12-06', 'Asia/Jakarta'));
        $this->assertFalse(IntakeSchedule::acceptable('2027-02-01', 'Asia/Jakarta'));
        $this->assertSame('Besok, Selasa, 8 Des 2026', IntakeSchedule::label(Carbon::parse('2026-12-08'), 'Asia/Jakarta'));
    }
}
