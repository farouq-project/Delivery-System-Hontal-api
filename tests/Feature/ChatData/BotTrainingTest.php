<?php

namespace Tests\Feature\ChatData;

use App\Models\Bot\BotEvalResult;
use App\Models\Bot\BotExample;
use App\Models\Bot\BotKbEntry;
use App\Models\Bot\BotLabel;
use App\Models\Bot\BotShadowDraft;
use App\Models\Bot\BotStyleGuide;
use App\Models\Merchant;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaDataSetting;
use App\Models\WaMessage;
use App\Services\BotTraining\KnowledgeBase;
use App\Services\Intake\ChatbotTexts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/** Part C: analysis, knowledge base, drafts, evaluation, shadow mode — per merchant, with consent, never sent */
class BotTrainingTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    /** @var list<string> the AI requests' system + user text, to check what was sent */
    private array $aiSeen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        config(['intake.ai.api_key' => 'test-key', 'intake.ai.base_url' => 'https://api.openai.com/v1']);
        Http::fake(function (Request $r) {
            if (!str_contains($r->url(), 'api.openai.com')) {
                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT']]]);
            }
            $body = $r->data();
            $this->aiSeen[] = $body['messages'][0]['content'] . "\n" . $body['messages'][1]['content'];
            $name = $body['response_format']['json_schema']['name'];
            $user = json_decode($body['messages'][1]['content'], true);
            $content = match ($name) {
                'intents' => ['items' => array_map(fn ($i) => ['i' => $i['i'], 'confidence' => 0.9,
                    'intent' => str_contains($i['text'], 'harga') ? 'price' : (str_contains($i['text'], 'pesan') ? 'order' : 'greeting')], $user)],
                'kb_entries' => ['entries' => [['questions' => ['harga telur berapa?', 'brp harganya kak'], 'answer' => 'Harga sesuai katalog ya kak 🙏']]],
                'tone' => ['tone' => 'Friendly and short, uses kak and 🙏.', 'greetings' => ['Halo kak'], 'closings' => ['Terima kasih kak 🙏']],
                'shop_reply' => ['reply' => 'Baik kak, harga telur sesuai katalog ya 🙏', 'handover' => false, 'intent' => 'price'],
            };
            return Http::response(['choices' => [['message' => ['content' => json_encode($content)]]],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100]]);
        });
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
    }

    /** A merchant whose live chats hold a few answered questions */
    private function shop(string $pnid = '1111', bool $consent = true): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp([], $pnid);
        WaDataSetting::create(['merchant_id' => $merchant->id, 'training_consent' => $consent]);
        $pairs = [
            ['berapa harga telur 1 kg kak? hp saya 0812-1111-2222', 'Telur omega 1 kg ada kak, harganya sesuai katalog ya 🙏', 120],
            ['kak mau pesan 2 tray ya', 'Siap kak, dicatat 2 tray 🙏', 60],
            ['harga tray berapa?', 'Untuk tray sesuai katalog kak, mau pesan berapa?', 900],
            ['halo kak', 'Halo kak, ada yang bisa dibantu? 😊', 30],
            ['pesan 1 kg kirim sore', 'Baik kak, dikirim sore ya', 200],
        ];
        foreach ($pairs as $i => [$q, $a, $sec]) {
            $wa = '62812000' . $pnid . $i;
            $c = WaConversation::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => $wa, 'profile_name' => 'Sari']);
            $at = now()->subDays(3)->setTime(9 + $i, 0);
            $m = WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $c->id, 'wa_id' => $wa,
                'direction' => 'inbound', 'type' => 'text', 'body' => $q, 'payload' => ['type' => 'text', 'text' => ['body' => $q]], 'status' => 'received']);
            $m->forceFill(['created_at' => $at])->saveQuietly();
            $r = WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $c->id, 'wa_id' => $wa,
                'direction' => 'outbound', 'event' => 'app_reply', 'type' => 'text', 'body' => $a, 'payload' => ['type' => 'text', 'text' => ['body' => $a]],
                'status' => 'sent', 'sent_at' => $at->copy()->addSeconds($sec)]);
            $r->forceFill(['created_at' => $at->copy()->addSeconds($sec)])->saveQuietly();
        }
        return [$merchant, $owner, $account];
    }

    private function url(Merchant $m, string $path = ''): string
    {
        return "/api/v1/admin/bot-training/merchants/{$m->id}" . ($path ? "/{$path}" : '');
    }

    public function test_bulk_review_approves_safe_drafts_and_keeps_prices_for_one_by_one_review(): void
    {
        [$merchant] = $this->shop();
        $admin = $this->admin();
        $entry = fn (string $answer, string $status = 'draft', string $key = '') => BotKbEntry::create(['merchant_id' => $merchant->id,
            'entry_key' => $key ?: uniqid('k', true), 'version' => 1, 'intent' => 'delivery', 'questions' => ['bisa kirim?'], 'answer' => $answer,
            'status' => $status, 'source' => 'ai', 'price_warning' => KnowledgeBase::hasPrice($answer)]);
        $a = $entry('Bisa kak, dikirim jam 8-17.');
        $b = $entry('Bisa kak, ongkir Rp 5.000.');          // a price: never approved in bulk
        $c = $entry('Sudah aktif', 'active');
        $d = $entry('Jam buka 07.00 kak');
        $other = Merchant::factory()->create();
        $stranger = BotKbEntry::create(['merchant_id' => $other->id, 'entry_key' => 'x', 'version' => 1, 'questions' => ['x'], 'answer' => 'x',
            'status' => 'draft', 'source' => 'ai', 'price_warning' => false]);

        $this->actingAs($admin)->postJson($this->url($merchant, 'kb-bulk'), ['ids' => [$a->id, $b->id, $c->id, $d->id, $stranger->id], 'action' => 'approve'])
            ->assertOk()->assertJsonPath('result.done', 2)->assertJsonPath('result.skipped.price', 1)->assertJsonPath('result.skipped.not_draft', 1);
        $this->assertSame(['active', 'draft', 'active', 'active'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status, $d->fresh()->status]);
        $this->assertSame('draft', $stranger->fresh()->status); // another merchant's entry is never touched

        $this->actingAs($admin)->postJson($this->url($merchant, 'kb-bulk'), ['ids' => [$a->id, $b->id], 'action' => 'archive'])->assertOk()->assertJsonPath('result.done', 2);
        $this->assertSame(['archived', 'archived'], [$a->fresh()->status, $b->fresh()->status]);

        // Examples: approving stops at the limit
        $examples = collect(range(1, 3))->map(fn ($i) => BotExample::create(['merchant_id' => $merchant->id, 'title' => "Contoh {$i}",
            'turns' => [['role' => 'customer', 'text' => 'halo'], ['role' => 'business', 'text' => 'halo kak']], 'status' => 'draft', 'source' => 'ai']));
        foreach (range(1, KnowledgeBase::MAX_EXAMPLES - 1) as $i) {
            BotExample::create(['merchant_id' => $merchant->id, 'turns' => [['role' => 'customer', 'text' => 'x'], ['role' => 'business', 'text' => 'y']], 'status' => 'active', 'source' => 'manual']);
        }
        $this->actingAs($admin)->postJson($this->url($merchant, 'examples-bulk'), ['ids' => $examples->pluck('id')->all(), 'action' => 'approve'])
            ->assertOk()->assertJsonPath('result.done', 1)->assertJsonPath('result.skipped.full', 2);
        $this->assertSame(KnowledgeBase::MAX_EXAMPLES, BotExample::where('merchant_id', $merchant->id)->where('status', 'active')->count());
        $this->actingAs($admin)->postJson($this->url($merchant, 'examples-bulk'), ['ids' => $examples->pluck('id')->all(), 'action' => 'reject'])->assertOk();

        // Only the labels the AI was unsure about
        BotLabel::insert([
            ['merchant_id' => $merchant->id, 'exchange_key' => 'l1', 'source' => 'live', 'customer_text' => 'sure', 'intent' => 'order', 'confidence' => 0.95, 'labeled_by' => 'ai', 'held_out' => false, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'exchange_key' => 'l2', 'source' => 'live', 'customer_text' => 'unsure', 'intent' => 'order', 'confidence' => 0.4, 'labeled_by' => 'ai', 'held_out' => false, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'exchange_key' => 'l3', 'source' => 'live', 'customer_text' => 'fixed', 'intent' => 'price', 'confidence' => 0.3, 'labeled_by' => 'admin', 'held_out' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(['unsure'], collect($this->actingAs($admin)->getJson($this->url($merchant, 'labels?uncertain=1'))->assertOk()->json('data'))->pluck('customer_text')->all());
        $this->assertCount(3, $this->actingAs($admin)->getJson($this->url($merchant, 'labels'))->json('data'));
    }

    public function test_analysis_needs_consent_labels_anonymized_text_and_reports_patterns(): void
    {
        [$merchant] = $this->shop('1111', false);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson($this->url($merchant, 'analyze'))->assertStatus(422);
        $this->assertSame([], $this->aiSeen);

        WaDataSetting::where('merchant_id', $merchant->id)->update(['training_consent' => true]);
        $res = $this->actingAs($admin)->postJson($this->url($merchant, 'analyze'))->assertOk();
        $this->assertSame(5, BotLabel::where('merchant_id', $merchant->id)->count());
        $this->assertStringNotContainsString('0812-1111-2222', implode(' ', $this->aiSeen)); // only anonymized text reaches the AI
        $this->assertStringContainsString('[NO_HP_1]', BotLabel::where('merchant_id', $merchant->id)->orderBy('id')->first()->customer_text);

        $report = $res->json('data.analysis.report');
        $byIntent = collect($report['intents'])->keyBy('intent');
        $this->assertSame([2, 2, 1], [$byIntent['price']['count'], $byIntent['order']['count'], $byIntent['greeting']['count']]);
        $this->assertNotEmpty($byIntent['price']['best_replies']);
        $this->assertSame(1, $report['peak_hours'][9]);
        $this->assertSame(262, $report['response_time']['avg_seconds']);
        $this->assertSame(['kak' => 5], array_slice($report['style']['address_terms'], 0, 1, true));
        $this->assertGreaterThan(0, $res->json('data.analysis.cost_usd'));

        // An admin's correction survives the next run
        $label = BotLabel::where('merchant_id', $merchant->id)->where('intent', 'greeting')->first();
        $this->actingAs($admin)->putJson($this->url($merchant, "labels/{$label->id}"), ['intent' => 'other'])->assertOk();
        BotLabel::where('merchant_id', $merchant->id)->where('id', '!=', $label->id)->update(['intent' => null]);
        $this->actingAs($admin)->postJson($this->url($merchant, 'analyze'))->assertOk();
        $this->assertSame(['other', 'admin'], [$label->fresh()->intent, $label->fresh()->labeled_by]);
    }

    public function test_knowledge_base_versions_approvals_and_price_warning(): void
    {
        [$merchant] = $this->shop();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson($this->url($merchant, 'kb'), ['intent' => 'delivery', 'questions' => ['bisa kirim besok?'], 'answer' => 'Bisa kak, pengiriman jam 8-17.'])->assertOk();
        $entry = BotKbEntry::sole();
        $this->assertSame(['draft', 1, false], [$entry->status, $entry->version, $entry->price_warning]);
        $this->actingAs($admin)->postJson($this->url($merchant, "kb/{$entry->id}/approve"))->assertOk();

        // Editing an active entry makes a new draft version; approving it archives the old one
        $this->actingAs($admin)->putJson($this->url($merchant, "kb/{$entry->id}"), ['questions' => ['bisa kirim besok?'], 'answer' => 'Bisa kak, ongkir Rp 10.000 ya.'])->assertOk();
        $v2 = BotKbEntry::where('version', 2)->sole();
        $this->assertSame(['draft', true], [$v2->status, $v2->price_warning]); // prices belong in the catalogue
        $this->assertSame('active', $entry->fresh()->status);
        $this->actingAs($admin)->postJson($this->url($merchant, "kb/{$v2->id}/approve"))->assertOk();
        $this->assertSame(['archived', 'active'], [$entry->fresh()->status, $v2->fresh()->status]);
        $this->assertCount(2, $this->actingAs($admin)->getJson($this->url($merchant, "kb-versions/{$entry->entry_key}"))->json('data'));
        $this->assertTrue(KnowledgeBase::hasPrice('harganya 65rb kak'));
        $this->assertFalse(KnowledgeBase::hasPrice('kirim jam 8 pagi, 2 tray'));
    }

    public function test_drafts_never_reach_the_live_bot_until_approved_and_only_with_the_switch_on(): void
    {
        [$merchantA] = $this->shop('1111');
        [$merchantB] = $this->shop('2222');
        $admin = $this->admin();
        $this->actingAs($admin)->postJson($this->url($merchantA, 'analyze'))->assertOk();
        $this->actingAs($admin)->postJson($this->url($merchantA, 'drafts'))->assertOk();

        $this->assertGreaterThan(0, BotKbEntry::where('merchant_id', $merchantA->id)->count());
        $this->assertSame(0, BotKbEntry::where('merchant_id', $merchantA->id)->where('status', '!=', 'draft')->count());
        $this->assertSame('draft', BotStyleGuide::where('merchant_id', $merchantA->id)->sole()->status);
        $this->assertSame(0, BotExample::where('merchant_id', $merchantA->id)->where('status', '!=', 'draft')->count());
        $this->assertGreaterThan(0, BotExample::where('merchant_id', $merchantA->id)->count());
        $this->assertSame([], ChatbotTexts::questions($merchantA->id)); // drafts: nothing for the live bot

        $entry = BotKbEntry::where('merchant_id', $merchantA->id)->first();
        $this->actingAs($admin)->postJson($this->url($merchantA, "kb/{$entry->id}/approve"))->assertOk();
        $this->assertSame([], ChatbotTexts::questions($merchantA->id)); // approved, but kb_live is off
        $this->actingAs($admin)->putJson("/api/v1/admin/chat-data/merchants/{$merchantA->id}/settings", ['kb_live' => true])->assertOk();
        $live = ChatbotTexts::questions($merchantA->id);
        $this->assertSame([-$entry->id], array_column($live, 'id'));
        $this->assertSame([], ChatbotTexts::questions($merchantB->id)); // never another merchant's entries

        // A draft written later does not change what the live bot uses
        $this->actingAs($admin)->postJson($this->url($merchantA, 'kb'), ['questions' => ['buka jam berapa?'], 'answer' => 'Jam 8 kak'])->assertOk();
        $this->assertCount(1, ChatbotTexts::questions($merchantA->id));
    }

    public function test_evaluation_holds_out_test_messages_and_reports_ratings_and_cost(): void
    {
        [$merchant] = $this->shop();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson($this->url($merchant, 'analyze'))->assertOk();
        $this->actingAs($admin)->postJson($this->url($merchant, 'eval-sets'), ['size' => 5])->assertOk();
        $held = BotLabel::where('merchant_id', $merchant->id)->where('held_out', true)->pluck('exchange_key');
        $this->assertCount(5, $held);

        // Drafts never use held-out messages
        $this->actingAs($admin)->postJson($this->url($merchant, 'drafts'))->assertOk();
        $this->assertSame(0, BotExample::where('merchant_id', $merchant->id)->whereIn('label_key', $held)->count());

        $setId = $this->actingAs($admin)->getJson($this->url($merchant))->json('data.eval_sets.0.id');
        $res = $this->actingAs($admin)->postJson($this->url($merchant, "eval-sets/{$setId}/run"), ['include_drafts' => true])->assertOk();
        $runId = $res->json('data.eval_sets.0.runs.0.id');
        $run = $this->actingAs($admin)->getJson($this->url($merchant, "eval-runs/{$runId}"))->assertOk();
        $this->assertCount(5, $run->json('data.results'));
        $this->assertSame('Baik kak, harga telur sesuai katalog ya 🙏', $run->json('data.results.0.bot_reply'));
        $this->assertGreaterThan(0, $run->json('data.scores.cost_usd'));

        $results = BotEvalResult::where('eval_run_id', $runId)->pluck('id');
        $this->actingAs($admin)->putJson($this->url($merchant, "eval-results/{$results[0]}"), ['rating' => 'good'])->assertOk();
        $scores = $this->actingAs($admin)->putJson($this->url($merchant, "eval-results/{$results[1]}"), ['rating' => 'should_handover'])->json('data.scores');
        $this->assertSame([2, 1, 0.5], [$scores['rated'], $scores['good'], $scores['good_share']]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/messages')); // offline: nothing sent to customers
    }

    public function test_shadow_mode_drafts_but_never_sends_and_pairs_the_admins_reply(): void
    {
        [$merchant, , $account] = $this->shop();
        $admin = $this->admin();
        $deliver = function (string $field, array $value) {
            $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [['field' => $field,
                'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + $value]]]]]);
            $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a')], $raw)->assertOk();
        };
        $msg = fn (string $id, string $text) => ['messages' => [['from' => '6281299990000', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]];

        $deliver('messages', $msg('wamid.SH0', 'harga telur berapa?'));
        $this->assertSame(0, BotShadowDraft::count()); // off by default

        // Consent is needed to switch it on
        WaDataSetting::where('merchant_id', $merchant->id)->update(['training_consent' => false]);
        $this->actingAs($admin)->putJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/settings", ['shadow_mode' => true])->assertStatus(422);
        WaDataSetting::where('merchant_id', $merchant->id)->update(['training_consent' => true]);
        $this->actingAs($admin)->putJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/settings", ['shadow_mode' => true])->assertOk();

        $deliver('messages', $msg('wamid.SH1', 'harga telur berapa kak?'));
        $draft = BotShadowDraft::sole();
        $this->assertSame('Baik kak, harga telur sesuai katalog ya 🙏', $draft->draft);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com') && str_ends_with($r->url(), '/messages'));
        $this->assertSame(0, WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('event', '!=', 'app_reply')->where('direction', 'outbound')->count());

        $deliver('smb_message_echoes', ['message_echoes' => [['from' => '6285100000001', 'to' => '6281299990000', 'id' => 'wamid.ADM1',
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Harga telur sesuai katalog ya kak 🙏']]]]);
        $draft->refresh();
        $this->assertSame('Harga telur sesuai katalog ya kak 🙏', $draft->admin_text);
        $this->assertGreaterThan(0.5, $draft->similarity);
        $report = $this->actingAs($admin)->putJson($this->url($merchant, "shadow/{$draft->id}"), ['rating' => 'as_good'])->json('data.report');
        $this->assertEquals([1, 1, 1.0], [$report['drafts'], $report['with_admin_reply'], $report['as_good_share']]);
    }

    public function test_one_merchants_data_never_reaches_another_merchants_bot(): void
    {
        [$merchantA] = $this->shop('1111');
        [$merchantB, $ownerB] = $this->shop('2222');
        $admin = $this->admin();
        $this->actingAs($admin)->postJson($this->url($merchantB, 'kb'), ['questions' => ['rahasia B?'], 'answer' => 'JAWABAN-RAHASIA-B'])->assertOk();
        $b = BotKbEntry::where('merchant_id', $merchantB->id)->sole();
        $this->actingAs($admin)->postJson($this->url($merchantB, "kb/{$b->id}/approve"))->assertOk();

        // A's evaluation prompt never contains B's knowledge base
        $this->actingAs($admin)->postJson($this->url($merchantA, 'analyze'))->assertOk();
        $this->actingAs($admin)->postJson($this->url($merchantA, 'eval-sets'), ['size' => 5])->assertOk();
        $setId = $this->actingAs($admin)->getJson($this->url($merchantA))->json('data.eval_sets.0.id');
        $this->aiSeen = [];
        $this->actingAs($admin)->postJson($this->url($merchantA, "eval-sets/{$setId}/run"))->assertOk();
        $this->assertNotEmpty($this->aiSeen);
        $this->assertStringNotContainsString('JAWABAN-RAHASIA-B', implode(' ', $this->aiSeen));

        // B's entry cannot be reached through A's URL; owners never reach these pages
        $this->actingAs($admin)->postJson($this->url($merchantA, "kb/{$b->id}/approve"))->assertNotFound();
        $this->actingAs($ownerB)->getJson($this->url($merchantB))->assertForbidden();
    }
}
