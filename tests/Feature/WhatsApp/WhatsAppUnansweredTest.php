<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\AdminAlert;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\OrderService;
use App\Services\WhatsApp\Pleasantries;
use App\Services\WhatsApp\WhatsAppClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** "Unanswered message" alerts: one alert when a customer's message waits too long for a reply. */
class WhatsAppUnansweredTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281200001234';
    private const SHOP     = '6281399990000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        config(['whatsapp.queue_connection' => 'database']); // delayed checks wait like in production
        Http::fake(['https://graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp',
            'contacts' => [['wa_id' => self::CUSTOMER]], 'messages' => [['id' => 'wamid.' . uniqid('', true)]]])]);
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));
    }

    private function shop(array $settings = [], string $phoneNumberId = '1111', string $secret = 'secret-a'): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp($settings + ['auto_reply_enabled' => false, 'unanswered_minutes' => 10], $phoneNumberId, $secret);
        $account->update(['display_phone_number' => '+62 813-9999-0000']);
        return [$merchant, $owner, $account];
    }

    private function webhook(string $field, array $value, string $phoneNumberId = '1111', string $secret = 'secret-a'): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => $field, 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId]] + $value,
        ]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret),
        ], $raw)->assertOk();
    }

    private function say(string $text, string $type = 'text', string $phoneNumberId = '1111', string $secret = 'secret-a'): void
    {
        $message = ['from' => self::CUSTOMER, 'id' => 'wamid.IN' . uniqid('', true), 'timestamp' => (string) now()->timestamp, 'type' => $type]
            + ($type === 'text' ? ['text' => ['body' => $text]] : [$type => ['id' => 'media-1']]);
        $this->webhook('messages', ['contacts' => [['wa_id' => self::CUSTOMER, 'profile' => ['name' => 'Sari']]], 'messages' => [$message]], $phoneNumberId, $secret);
    }

    private function replyFromApp(string $text): void
    {
        $this->webhook('smb_message_echoes', ['message_echoes' => [['from' => self::SHOP, 'to' => self::CUSTOMER, 'id' => 'wamid.E' . uniqid('', true),
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    }

    /** The cron worker's run: whatever is due on the WhatsApp queue */
    private function minutesLater(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
    }

    private function alerts(string $kind = 'unanswered')
    {
        return AdminAlert::withoutGlobalScopes()->where('kind', $kind)->where('channel', 'in_app')->orderBy('id')->get();
    }

    // ── The alert ───────────────────────────────────────────────────────────────────────

    public function test_a_message_waiting_longer_than_the_merchants_minutes_alerts_once(): void
    {
        [, $owner] = $this->shop();

        $this->say('Kak, besok bisa kirim 3 galon?');
        $this->minutesLater(9);
        $this->assertCount(0, $this->alerts());

        $this->minutesLater(2);
        $alert = $this->alerts()->sole();
        $this->assertSame('Pesan pelanggan belum dibalas', $alert->title);
        $this->assertSame('Sari (0812-0000-1234): “Kak, besok bisa kirim 3 galon?” — belum dibalas 11 menit.', $alert->body);
        $this->assertStringEndsWith('/settings?tab=whatsapp', $alert->url);

        // Listed as waiting in Settings, with when it started and how the admins were alerted
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')
            ->assertJsonPath('data.0.questions.0.reason', 'unanswered')
            ->assertJsonPath('data.0.alert_channels.0.channel', 'in_app')
            ->assertJsonPath('data.0.waiting_since', Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->toJSON());

        // More messages before anyone answers: still one alert for this stretch
        $this->say('Halo kak?');
        $this->minutesLater(15);
        $this->assertCount(1, $this->alerts());
    }

    public function test_the_alert_links_to_the_customers_order_on_the_way(): void
    {
        [$merchant] = $this->shop();
        $this->orderFor($merchant, ['status' => 'assigned', 'order_number' => 'ORD-55']);

        $this->say('Kak alamat saya pindah ke blok C');
        $this->minutesLater(11);

        $this->assertStringEndsWith('/orders?search=ORD-55', $this->alerts()->sole()->url);
    }

    public function test_the_merchants_minutes_and_switch_are_used(): void
    {
        $this->shop(['unanswered_minutes' => 5]);
        $this->say('kak ada stok galon?');
        $this->minutesLater(6);
        $this->assertCount(1, $this->alerts());

        TenantWaSetting::withoutGlobalScopes()->update(['unanswered_alert_enabled' => false]);
        WaConversation::withoutGlobalScopes()->first()->resolveQuestions('admin');
        $this->say('kak jadi kirim?');
        $this->minutesLater(30);
        $this->assertCount(1, $this->alerts()); // switched off: no new alert
    }

    // ── What answers a customer ─────────────────────────────────────────────────────────

    public function test_a_reply_from_the_whatsapp_business_app_answers(): void
    {
        $this->shop();
        $this->say('kak bisa COD?');
        $this->minutesLater(3);
        $this->replyFromApp('Bisa kak');
        $this->minutesLater(20);

        $this->assertCount(0, $this->alerts());
        $this->assertNull(WaConversation::withoutGlobalScopes()->where('wa_id', self::CUSTOMER)->value('unanswered_since'));
    }

    public function test_a_tracking_auto_reply_answers(): void
    {
        [$merchant] = $this->shop(['auto_reply_enabled' => true]);
        $this->orderFor($merchant, ['status' => 'assigned']);

        $this->say('kak sampai mana ya?');
        $this->minutesLater(20);

        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->count());
        $this->assertCount(0, $this->alerts());
    }

    public function test_a_reply_sent_from_hontal_answers(): void
    {
        [$merchant] = $this->shop();
        $this->say('kak bisa minta invoice?');
        $chat = WaConversation::withoutGlobalScopes()->where('wa_id', self::CUSTOMER)->sole();
        $reply = WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $chat->wa_account_id, 'wa_conversation_id' => $chat->id,
            'direction' => 'outbound', 'event' => 'reply', 'type' => 'text', 'wa_id' => self::CUSTOMER, 'status' => 'queued',
            'payload' => WhatsAppClient::textPayload(self::CUSTOMER, 'Baik kak, kami kirim')]);

        (new SendWhatsAppMessage($reply->id))->handle(app(WhatsAppClient::class));
        $this->minutesLater(20);

        $this->assertSame('sent', $reply->fresh()->status);
        $this->assertCount(0, $this->alerts());
    }

    public function test_mark_handled_answers_before_and_after_the_alert(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak harga galon berapa?');
        $chat = WaConversation::withoutGlobalScopes()->where('wa_id', self::CUSTOMER)->sole();
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/conversations/{$chat->id}/resolve")->assertNoContent();
        $this->minutesLater(20);
        $this->assertCount(0, $this->alerts());

        $this->say('kak?');
        $this->minutesLater(11);
        $this->assertCount(1, $this->alerts());
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/conversations/{$chat->id}/resolve")->assertNoContent();
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(0, 'data');
    }

    public function test_order_notification_templates_are_not_a_reply(): void
    {
        [$merchant, $owner] = $this->shop();
        $order = $this->orderFor($merchant);
        $this->say('kak pesanan saya kapan dikirim?');

        app(OrderService::class)->transition($order, 'assigned', $owner); // "driver assigned" goes out
        $this->minutesLater(11);

        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'assigned')->where('status', 'sent')->count());
        $this->assertCount(1, $this->alerts());
    }

    // ── Pleasantries and bursts ─────────────────────────────────────────────────────────

    public function test_thanks_acknowledgements_emoji_and_stickers_alone_do_not_alert(): void
    {
        $this->shop();
        $this->say('ok kak 🙏');
        $this->say('makasih ya kak');
        $this->say('', 'sticker');
        $this->say('👍👍');
        $this->minutesLater(30);

        $this->assertCount(0, $this->alerts());
    }

    public function test_a_question_with_thanks_alerts(): void
    {
        $this->shop();
        $this->say('kalau dikirim sore bisa kak? terima kasih');
        $this->minutesLater(11);

        $this->assertCount(1, $this->alerts());
    }

    public function test_a_burst_alerts_if_any_message_needs_a_reply_and_lists_them_all(): void
    {
        $this->shop();
        $this->say('ok kak');
        $this->minutesLater(4);
        $this->say('tapi alamatnya ganti ya');
        $this->say('makasih');
        $this->minutesLater(11);

        $alert = $this->alerts()->sole();
        $this->assertStringContainsString('“tapi alamatnya ganti ya” / “makasih”', $alert->body);
    }

    public function test_pleasantry_detection(): void
    {
        foreach (['ok', 'oke', 'okee', 'okeh', 'sip', 'siap', 'baik', 'noted', 'iya', 'y', 'terima kasih', 'terimakasih', 'makasih', 'mksh',
                  'thanks', 'thx', 'tq', 'Ok kak!', 'siap min 👍', 'makasih ya kak 😊', 'Terima kasih banyak kak 🙏🙏', '👍', '😊🙏'] as $text) {
            $this->assertFalse(Pleasantries::needsReply('text', $text), "pleasantry: {$text}");
        }
        foreach (['kalau dikirim sore bisa kak? terima kasih', 'ok kak, besok kirim 2 galon', 'makasih, alamat saya pindah', '?', 'halo kak', 'ok 2'] as $text) {
            $this->assertTrue(Pleasantries::needsReply('text', $text), "needs a reply: {$text}");
        }
        $this->assertFalse(Pleasantries::needsReply('sticker', null));
        $this->assertFalse(Pleasantries::needsReply('reaction', null));
        $this->assertTrue(Pleasantries::needsReply('image', null));
        $this->assertTrue(Pleasantries::needsReply('location', null));
    }

    // ── Quiet hours ─────────────────────────────────────────────────────────────────────

    public function test_inside_quiet_hours_the_alert_waits_until_they_end(): void
    {
        [, $owner] = $this->shop(['quiet_hours_enabled' => true, 'quiet_start' => '21:00', 'quiet_end' => '07:00']);
        $this->travelTo(Carbon::parse('2026-12-07 22:00:00', 'Asia/Jakarta'));

        $this->say('kak besok pagi bisa kirim?');
        $this->minutesLater(11);
        $this->assertCount(0, $this->alerts());
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')
            ->assertJsonPath('data.0.alert_held_until', Carbon::parse('2026-12-08 07:00:00', 'Asia/Jakarta')->toJSON());

        $this->travelTo(Carbon::parse('2026-12-08 07:00:30', 'Asia/Jakarta'));
        $this->minutesLater(1);
        $this->assertCount(1, $this->alerts());
    }

    public function test_answered_during_quiet_hours_means_no_alert_when_they_end(): void
    {
        $this->shop(['quiet_hours_enabled' => true, 'quiet_start' => '21:00', 'quiet_end' => '07:00']);
        $this->travelTo(Carbon::parse('2026-12-07 22:00:00', 'Asia/Jakarta'));
        $this->say('kak besok pagi bisa kirim?');
        $this->minutesLater(11);
        $this->replyFromApp('Bisa kak, jam 8 ya');

        $this->travelTo(Carbon::parse('2026-12-08 07:05:00', 'Asia/Jakarta'));
        $this->minutesLater(1);
        $this->assertCount(0, $this->alerts());
    }

    public function test_quiet_hours_need_two_different_times(): void
    {
        [, $owner] = $this->shop();
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['quiet_hours_enabled' => true])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['quiet_hours_enabled' => true, 'quiet_start' => '21:00', 'quiet_end' => '21:00'])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['quiet_hours_enabled' => true, 'quiet_start' => '21:00', 'quiet_end' => '07:00', 'unanswered_minutes' => 15])
            ->assertOk()->assertJsonPath('data.settings.quiet_start', '21:00')->assertJsonPath('data.settings.unanswered_minutes', 15);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['unanswered_minutes' => 1])->assertStatus(422);
    }

    // ── Throttling and the tracking-question alert ──────────────────────────────────────

    public function test_after_an_answer_a_new_unanswered_message_alerts_again(): void
    {
        $this->shop();
        $this->say('kak ready?');
        $this->minutesLater(11);
        $this->replyFromApp('Ready kak');
        $this->say('ok kak, kirim 2 ya');
        $this->minutesLater(11);

        $this->assertCount(2, $this->alerts());
    }

    public function test_a_tracking_question_alert_is_not_followed_by_an_unanswered_alert(): void
    {
        [$merchant] = $this->shop(['auto_reply_enabled' => true]);
        $this->questionTemplate($merchant);

        $this->say('kak pesanan saya sampai mana?'); // no order on the way: the tracking question alert
        $this->minutesLater(11);
        $this->say('kak?');
        $this->minutesLater(11);

        $this->assertCount(1, $this->alerts('question'));
        $this->assertCount(0, $this->alerts('unanswered'));
    }

    // ── Tenant isolation ────────────────────────────────────────────────────────────────

    public function test_each_merchant_only_sees_and_alerts_its_own_customers(): void
    {
        [$a, $ownerA] = $this->shop();
        [$b, $ownerB] = $this->shop(['unanswered_alert_enabled' => false], '2222', 'secret-b');

        $this->say('kak ada promo?', 'text', '1111', 'secret-a');
        $this->say('kak ada promo?', 'text', '2222', 'secret-b');
        $this->minutesLater(11);

        $this->assertSame([$a->id], $this->alerts()->pluck('merchant_id')->all());
        $this->actingAs($ownerA)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(1, 'data');
        $this->actingAs($ownerB)->getJson('/api/v1/whatsapp/attention')->assertJsonCount(0, 'data');
        $this->actingAs($ownerB)->getJson('/api/v1/alerts')->assertJsonPath('unread', 0);
        $chatA = WaConversation::withoutGlobalScopes()->where('merchant_id', $a->id)->sole();
        $this->actingAs($ownerB)->postJson("/api/v1/whatsapp/conversations/{$chatA->id}/resolve")->assertNotFound();
        $this->assertSame(WaAccount::activeFor($b->id)->id, WaConversation::withoutGlobalScopes()->where('merchant_id', $b->id)->value('wa_account_id'));
    }
}
