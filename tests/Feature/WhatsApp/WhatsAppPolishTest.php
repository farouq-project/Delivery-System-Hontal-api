<?php

namespace Tests\Feature\WhatsApp;

use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Fixes after the first live test: admin alert, waiting questions, time zones, link previews. */
class WhatsAppPolishTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281200001234'; // orderFor()'s 0812-0000-1234
    private const SHOP     = '6281399990000'; // the connected business number

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    /** A merchant with the auto-reply on, both admin templates, and the shop number +62 813-9999-0000. */
    private function shop(string $adminNumber = '0811-2222-3333'): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true, 'admin_wa_number' => $adminNumber]);
        $account->update(['display_phone_number' => '+62 813-9999-0000']);
        $this->questionTemplate($merchant);
        $this->adminTemplate($merchant);
        return [$merchant, $owner, $account];
    }

    /** Every send gets its own message id (wamid is unique) */
    private function fakeGraph(): void
    {
        Http::fake([self::GRAPH => fn () => Http::response(['messaging_product' => 'whatsapp',
            'contacts' => [['wa_id' => self::CUSTOMER]], 'messages' => [['id' => 'wamid.' . uniqid('', true)]]])]);
    }

    private function webhook(string $field, array $value)
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => $field, 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + $value,
        ]]]]]);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function ask(string $text, ?int $timestamp = null)
    {
        return $this->webhook('messages', [
            'contacts' => [['wa_id' => self::CUSTOMER, 'profile' => ['name' => 'Sari']]],
            'messages' => [['from' => self::CUSTOMER, 'id' => 'wamid.IN' . uniqid(), 'timestamp' => (string) ($timestamp ?? now()->timestamp),
                            'type' => 'text', 'text' => ['body' => $text]]],
        ]);
    }

    private function messages()
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();
    }

    private function chat(): WaConversation
    {
        return WaConversation::withoutGlobalScope(MerchantScope::class)->where('wa_id', self::CUSTOMER)->sole();
    }

    // ── 1. Admin alert to the shop's own number ─────────────────────────────────────────

    public function test_the_shops_own_number_cannot_be_the_admin_number(): void
    {
        [, $owner] = $this->shop();

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['admin_wa_number' => '+62 813 9999 0000'])
            ->assertStatus(422)->assertJsonPath('errors.admin_wa_number.0', WaAccount::OWN_NUMBER_ERROR);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['admin_wa_number' => '0811-2222-3333'])
            ->assertOk()->assertJsonPath('data.admin_number_is_business', false);
    }

    public function test_an_alert_to_the_shops_own_number_is_logged_as_skipped_not_sent(): void
    {
        [, $owner] = $this->shop('0813-9999-0000'); // saved before the check existed
        Http::fake();

        $this->ask('Sudah sampai mana kak?');

        Http::assertNothingSent();
        $alert = $this->messages()->firstWhere('event', 'inquiry_admin');
        $this->assertSame(['skipped', WaAccount::OWN_NUMBER_ERROR], [$alert->status, $alert->error_message]);
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertJsonPath('data.admin_number_is_business', true);
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')
            ->assertJsonPath('data.0.questions.0.alert.status', 'skipped')
            ->assertJsonPath('data.0.questions.0.alert.error', WaAccount::OWN_NUMBER_ERROR);
    }

    public function test_the_failed_delivery_alert_is_not_sent_to_the_shops_own_number(): void
    {
        [$merchant, $owner] = $this->shop('0813-9999-0000');
        $order = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->fakeGraph();

        app(OrderService::class)->transition($order, 'failed', $owner, ['reason' => 'Toko tutup']);

        Http::assertSentCount(1); // the customer's message only
        $alert = $this->messages()->firstWhere('event', 'failed_admin');
        $this->assertSame(['skipped', WaAccount::OWN_NUMBER_ERROR], [$alert->status, $alert->error_message]);
    }

    // ── 2. Every flagged question is kept with its own text and time ────────────────────

    public function test_each_flagged_question_keeps_its_own_text_and_time(): void
    {
        [, $owner] = $this->shop();
        $this->fakeGraph();

        $this->travelTo(Carbon::parse('2026-12-06 22:13:10'));
        $this->ask('Sudah sampai mana kak?');
        $this->travelTo(Carbon::parse('2026-12-06 22:16:40'));
        $this->ask('Kak posisi kurir dimana?');
        $this->ask('Terima kasih kak'); // not a question: not listed, overwrites nothing

        $response = $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')->assertOk()->assertJsonCount(1, 'data');
        $questions = $response->json('data.0.questions');
        $this->assertSame(['Sudah sampai mana kak?', 'Kak posisi kurir dimana?'], array_column($questions, 'body'));
        $this->assertSame(['2026-12-06 22:13:10', '2026-12-06 22:16:40'], array_map(
            fn ($q) => Carbon::parse($q['received_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'), $questions));
        $this->assertNotNull($questions[0]['alert']);  // alerted once
        $this->assertNull($questions[1]['alert']);     // within 10 minutes: no second alert
    }

    // ── 3. Waiting questions resolve themselves ─────────────────────────────────────────

    public function test_a_later_auto_reply_resolves_the_customers_waiting_questions(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->fakeGraph();
        $this->ask('Sudah sampai mana kak?'); // no order on the way yet: flagged
        $this->orderFor($merchant, ['status' => 'assigned']);

        $this->ask('Estimasi sampai jam berapa?'); // now answered with the link

        $first = $this->messages()->firstWhere('body', 'Sudah sampai mana kak?');
        $this->assertSame('auto_reply', $first->resolved_by);
        $this->assertNotNull($first->resolved_at);
        $this->assertFalse($this->chat()->needs_attention);
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(0, 'data');
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertJsonPath('data.attention_count', 0);
    }

    public function test_marking_handled_resolves_all_of_the_customers_questions(): void
    {
        [, $owner] = $this->shop();
        $this->fakeGraph();
        $this->ask('sampai mana?');
        $this->ask('posisi kurir?');

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/conversations/{$this->chat()->id}/resolve")->assertNoContent();

        $this->assertSame(['admin', 'admin'], $this->messages()->whereNotNull('attention_reason')->pluck('resolved_by')->all());
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(0, 'data');
    }

    public function test_a_reply_from_the_whatsapp_business_app_is_logged_and_resolves_the_questions(): void
    {
        [, $owner] = $this->shop();
        $this->fakeGraph();
        $this->ask('sampai mana?');
        $echo = ['message_echoes' => [['from' => self::SHOP, 'to' => self::CUSTOMER, 'id' => 'wamid.ECHO1',
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Sebentar lagi sampai kak']]]];

        $this->webhook('smb_message_echoes', $echo);
        $this->webhook('smb_message_echoes', $echo); // Meta can send the same event twice

        $reply = $this->messages()->where('event', 'app_reply')->sole();
        $this->assertSame(['outbound', 'Sebentar lagi sampai kak', 'sent', self::CUSTOMER], [$reply->direction, $reply->body, $reply->status, $reply->wa_id]);
        $this->assertSame('app_reply', $this->messages()->firstWhere('body', 'sampai mana?')->resolved_by);
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(0, 'data');
    }

    // ── 4. Meta's timestamps are stored in the app's time zone ──────────────────────────

    public function test_webhook_times_are_stored_in_the_apps_time_zone(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->travelTo(Carbon::parse('2026-12-06 22:14:03', 'Asia/Jakarta'));
        $order = $this->orderFor($merchant);
        $this->fakeGraphOk('wamid.TZ1');
        app(OrderService::class)->transition($order, 'assigned', $owner);
        $deliveredAt = Carbon::parse('2026-12-06 22:14:11', 'Asia/Jakarta');

        $this->webhook('messages', ['statuses' => [
            ['id' => 'wamid.TZ1', 'status' => 'read', 'timestamp' => (string) $deliveredAt->timestamp, 'recipient_id' => self::CUSTOMER],
        ]]);
        $this->ask('Terima kasih', $deliveredAt->copy()->addMinutes(5)->timestamp);

        $sent = $this->messages()->firstWhere('wamid', 'wamid.TZ1');
        $this->assertSame('2026-12-06 22:14:11', $sent->getRawOriginal('read_at'));      // not 15:14:11 (UTC clock time)
        $this->assertSame('2026-12-06 22:14:11', $sent->getRawOriginal('delivered_at'));
        $this->assertSame('2026-12-06 22:19:11', $this->chat()->getRawOriginal('last_inbound_at'));
        $this->actingAs($owner)->getJson("/api/v1/orders/{$order->id}/whatsapp-messages")->assertJsonPath('timezone', $merchant->fresh()->timezone ?: config('app.timezone'));
    }

    // ── 5. Link preview data for the tracking page ──────────────────────────────────────

    public function test_link_preview_data_has_only_the_order_number_and_shop_name(): void
    {
        [$merchant] = $this->shop();
        $order = $this->orderFor($merchant, ['status' => 'assigned', 'order_number' => 'ORD-20261206-0001']);

        $response = $this->getJson('/api/v1/track/' . $order->tracking_token . '/meta')->assertOk();

        $this->assertSame(['order_number' => 'ORD-20261206-0001', 'merchant_name' => $merchant->company_name], $response->json('data'));
        $this->assertSame(['data'], array_keys($response->json())); // nothing about the customer, driver or address
    }

    public function test_link_preview_data_follows_the_tracking_page_rules(): void
    {
        [$merchant] = $this->shop();
        $order = $this->orderFor($merchant, ['status' => 'assigned']);

        $this->getJson('/api/v1/track/not-a-real-token/meta')->assertNotFound();
        config(['tracking.allow_ulid_links' => false]);
        $this->getJson('/api/v1/track/' . $order->ulid . '/meta')->assertNotFound();
        MerchantSetting::create(['merchant_id' => $merchant->id, 'public_tracking_enabled' => false]);
        $this->getJson('/api/v1/track/' . $order->tracking_token . '/meta')->assertNotFound();
    }
}
