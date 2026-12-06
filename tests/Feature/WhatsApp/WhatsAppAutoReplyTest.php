<?php

namespace Tests\Feature\WhatsApp;

use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\WhatsApp\TrackingAutoReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use App\Services\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WhatsAppAutoReplyTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281200001234'; // orderFor()'s 0812-0000-1234

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    private function shop(array $settings = []): array
    {
        return $this->merchantWithWhatsApp(['auto_reply_enabled' => true, 'admin_wa_number' => '0813-9999-0000'] + $settings);
    }

    /** A signed webhook with one text message from the customer */
    private function ask(string $text, string $from = self::CUSTOMER, string $phoneNumberId = '1111', ?int $timestamp = null, ?string $name = 'Sari')
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId],
                'contacts' => $name === null ? [] : [['wa_id' => $from, 'profile' => ['name' => $name]]],
                'messages' => [['from' => $from, 'id' => 'wamid.IN' . uniqid(), 'timestamp' => (string) ($timestamp ?? now()->timestamp),
                                'type' => 'text', 'text' => ['body' => $text]]],
            ],
        ]]]]];
        $raw = json_encode($payload);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function outbound(string $event)
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'outbound')->where('event', $event)->get();
    }

    private function chat(): WaConversation
    {
        return WaConversation::withoutGlobalScope(MerchantScope::class)->where('wa_id', self::CUSTOMER)->sole();
    }

    public function test_a_tracking_question_gets_the_link_of_the_one_order_on_the_way(): void
    {
        [$merchant] = $this->shop();
        $order = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->orderFor($merchant, ['status' => 'delivered']); // done orders do not count
        $this->fakeGraphOk();

        $this->ask('Kak, pesanannya sampai mana ya?');

        $link = 'https://app.test/track/' . $order->fresh()->tracking_token;
        $reply = $this->outbound('auto_reply')->sole();
        $this->assertSame($order->id, $reply->order_id);
        $this->assertSame('text', $reply->type);
        $this->assertSame('Oh baik kak, untuk pesanan kakak bisa dilihat di link tracking berikut ya kak 😊 ' . $link, $reply->body);
        Http::assertSent(fn (Request $r) => $r['type'] === 'text' && $r['to'] === self::CUSTOMER && $r['text']['body'] === $reply->body);

        // Both the question and the reply show in the order's WhatsApp log
        $this->assertSame(['inbound', 'outbound'], WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('order_id', $order->id)->orderBy('id')->pluck('direction')->all());
    }

    public function test_the_auto_reply_is_off_by_default(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $this->ask('sampai mana kak?');

        Http::assertNothingSent();
        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->count()); // only the stored question
        $this->assertFalse($this->chat()->needs_attention);
    }

    public function test_the_master_switch_off_means_no_auto_reply(): void
    {
        [$merchant] = $this->shop(['enabled' => false]);
        $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $this->ask('sampai mana kak?');

        Http::assertNothingSent();
    }

    public function test_messages_without_a_keyword_are_left_alone(): void
    {
        [$merchant] = $this->shop();
        $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $this->ask('Terima kasih kak, sudah saya transfer');

        Http::assertNothingSent();
        $this->assertFalse($this->chat()->needs_attention);
    }

    public function test_keywords_ignore_case_spaces_and_punctuation(): void
    {
        $keywords = TenantWaSetting::DEFAULT_KEYWORDS;
        $this->assertTrue(TrackingAutoReply::matches('KURIRNYA DI MANA??', $keywords));
        $this->assertTrue(TrackingAutoReply::matches('posisinya udah dmn kak', $keywords));
        $this->assertTrue(TrackingAutoReply::matches('Jam berapa sampai ya?', $keywords));
        $this->assertFalse(TrackingAutoReply::matches('Halo kak, mau pesan galon 2', $keywords));
    }

    public function test_at_most_one_reply_per_order_every_ten_minutes(): void
    {
        [$merchant] = $this->shop();
        $this->orderFor($merchant, ['status' => 'assigned']);
        $this->fakeGraphOk();

        $this->ask('sampai mana?');
        $this->travel(5)->minutes();
        $this->ask('kak sampai mana??');
        $this->assertCount(1, $this->outbound('auto_reply'));

        $this->travel(6)->minutes();
        $this->ask('kapan sampai kak');
        $this->assertCount(2, $this->outbound('auto_reply'));
    }

    public function test_messages_older_than_a_day_are_not_answered(): void
    {
        [$merchant] = $this->shop();
        $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $this->ask('sampai mana?', timestamp: now()->subHours(25)->timestamp);

        Http::assertNothingSent();
    }

    private function alertParams(): array
    {
        $alert = $this->outbound('inquiry_admin')->sole();
        $this->assertSame('6281399990000', $alert->wa_id);
        return collect($alert->payload['template']['components'][0]['parameters'])->pluck('text')->all();
    }

    public function test_no_order_on_the_way_flags_the_chat_and_alerts_the_admin_once(): void
    {
        [$merchant] = $this->shop();
        $this->questionTemplate($merchant);
        $this->adminTemplate($merchant);
        $this->orderFor($merchant, ['status' => 'delivered']);
        $this->fakeGraphOk();
        Log::spy();

        $this->ask('Pesanan saya sampai mana ya kak?');
        $this->ask('kak posisi kurir dimana?');

        $this->assertCount(0, $this->outbound('auto_reply'));
        $chat = $this->chat();
        $this->assertTrue($chat->needs_attention);
        $this->assertSame('no_active_order', $chat->attention_reason);

        // hontal_pertanyaan_admin: "Pelanggan: {{1}}. Pesan: {{2}}." — the second question within 10 minutes adds no alert
        $this->assertSame('hontal_pertanyaan_admin', $this->outbound('inquiry_admin')->sole()->template_name);
        $this->assertSame(['Sari (0812-0000-1234)', 'Pesanan saya sampai mana ya kak?'], $this->alertParams());
        Http::assertSentCount(1);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_without_a_question_template_the_failed_delivery_admin_template_is_used(): void
    {
        [$merchant] = $this->shop();
        $this->adminTemplate($merchant);
        $this->fakeGraphOk();
        Log::spy();

        $this->ask('Pesanan saya sampai mana ya kak?');

        $this->assertSame('hontal_kendala_admin', $this->outbound('inquiry_admin')->sole()->template_name);
        $params = $this->alertParams();
        $this->assertSame('-', $params[0]);
        $this->assertStringContainsString('tidak ada pesanan yang sedang diantar', $params[2]);
        $this->assertStringContainsString('Pesanan saya sampai mana ya kak?', $params[2]);
        $this->assertSame('0812-0000-1234', $params[3]);
        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn ($message, $context) => str_contains($message, 'no template for customer question alerts')
                && $context['merchant_id'] === $merchant->id);
    }

    public function test_the_question_alert_uses_the_customer_record_or_just_the_phone(): void
    {
        [$merchant] = $this->shop();
        $this->questionTemplate($merchant);
        \App\Models\Customer::factory()->create(['merchant_id' => $merchant->id, 'customer_name' => 'Ibu Sari Wulandari', 'phone' => '0812-0000-1234']);
        $this->fakeGraphOk();

        $this->ask('sampai mana?', name: 'sari 🌸');
        $this->ask('posisi kurir dimana kak?', from: '6285700001111', name: null);

        $alerts = $this->outbound('inquiry_admin')->map(fn ($m) => $m->payload['template']['components'][0]['parameters'][0]['text'])->all();
        $this->assertSame(['Ibu Sari Wulandari (0812-0000-1234)', '0857-0000-1111'], $alerts);
    }

    public function test_long_questions_are_trimmed_in_the_alert(): void
    {
        [$merchant] = $this->shop();
        $this->questionTemplate($merchant);
        $this->fakeGraphOk();

        $this->ask("Kak sampai mana ya?\n\n" . str_repeat('tolong dicek ya kak ', 40));

        $question = $this->alertParams()[1];
        $this->assertLessThanOrEqual(303, mb_strlen($question));
        $this->assertStringStartsWith('Kak sampai mana ya? tolong', $question); // new lines are not allowed in template values
        $this->assertStringEndsWith('...', $question);
    }

    public function test_only_admin_alerts_may_use_the_customers_question(): void
    {
        [, $owner] = $this->merchantWithWhatsApp();
        $create = fn (string $name, string $event) => $this->actingAs($owner)->postJson('/api/v1/whatsapp/templates', [
            'name' => $name, 'language' => 'id', 'event' => $event, 'parameters' => ['customer_contact', 'customer_question'],
        ]);

        $create('leaky_customer', 'arriving')->assertStatus(422)->assertJsonValidationErrors(['parameters.0', 'parameters.1']);
        $create('leaky_failure_alert', 'failed_admin')->assertStatus(422);
        $create('hontal_pertanyaan_admin', 'inquiry_admin')->assertCreated();
    }

    public function test_phone_numbers_are_shown_the_way_people_write_them(): void
    {
        $this->assertSame('0812-0000-1234', PhoneNumber::display('6281200001234'));
        $this->assertSame('0812-3456-789', PhoneNumber::display('628123456789'));
        $this->assertSame('0812-3456-78901', PhoneNumber::display('6281234567890' . '1'));
        $this->assertSame('+6591234567', PhoneNumber::display('6591234567'));
    }

    public function test_several_orders_on_the_way_are_not_answered(): void
    {
        [$merchant] = $this->shop();
        $this->adminTemplate($merchant);
        $this->orderFor($merchant, ['status' => 'assigned', 'order_number' => 'ORD-A']);
        $this->orderFor($merchant, ['status' => 'in_progress', 'order_number' => 'ORD-B', 'customer_phone' => '+62 812 0000 1234']);
        $this->fakeGraphOk();

        $this->ask('estimasi sampai jam berapa?');

        $this->assertCount(0, $this->outbound('auto_reply'));
        $this->assertSame('several_active_orders', $this->chat()->attention_reason);
        $params = collect($this->outbound('inquiry_admin')->sole()->payload['template']['components'][0]['parameters'])->pluck('text');
        $this->assertSame('ORD-A, ORD-B', $params[0]);
    }

    public function test_kirim_orders_and_other_merchants_orders_do_not_count(): void
    {
        [$merchant] = $this->shop();
        [$other] = $this->merchantWithWhatsApp([], '2222', 'secret-b');
        $this->orderFor($other, ['status' => 'assigned']);
        $this->orderFor($merchant, ['status' => 'assigned', 'delivery_type' => 'hontal_kirim']);
        Http::fake();

        $this->ask('sampai mana kak');

        Http::assertNothingSent(); // flagged; no admin template configured, so no alert either
        $this->assertSame('no_active_order', $this->chat()->attention_reason);
        $this->assertSame($merchant->id, $this->chat()->merchant_id);
    }

    public function test_the_merchants_keywords_and_reply_are_used(): void
    {
        [$merchant] = $this->shop(['auto_reply_keywords' => ['paketku dimana'], 'auto_reply_text' => 'Bisa dicek di {link} ya']);
        $order = $this->orderFor($merchant, ['status' => 'assigned']);
        $this->fakeGraphOk();

        $this->ask('sampai mana?'); // a default keyword, but this merchant replaced them
        $this->ask('Paketku di mana kak?');

        $this->assertSame('Bisa dicek di https://app.test/track/' . $order->fresh()->tracking_token . ' ya', $this->outbound('auto_reply')->sole()->body);
    }

    public function test_no_link_is_sent_while_public_tracking_is_off(): void
    {
        [$merchant] = $this->shop();
        MerchantSetting::create(['merchant_id' => $merchant->id, 'public_tracking_enabled' => false]);
        $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $this->ask('sampai mana?');

        $this->assertCount(0, $this->outbound('auto_reply'));
        $this->assertSame('tracking_off', $this->chat()->attention_reason);
    }

    public function test_settings_check_the_reply_and_keep_defaults_as_defaults(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['auto_reply_text' => 'Cek aplikasi ya kak'])
            ->assertStatus(422)->assertJsonValidationErrors('auto_reply_text');

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', [
            'auto_reply_enabled' => true, 'auto_reply_keywords' => TenantWaSetting::DEFAULT_KEYWORDS,
            'auto_reply_text' => TenantWaSetting::DEFAULT_REPLY, 'eta_fallback_minutes' => 45, 'stop_minutes' => 4,
        ])->assertOk()->assertJsonPath('data.auto_reply_defaults.text', TenantWaSetting::DEFAULT_REPLY);

        $settings = TenantWaSetting::forMerchant($merchant->id);
        $this->assertTrue($settings->auto_reply_enabled);
        $this->assertNull($settings->auto_reply_keywords); // equal to the defaults: follows future default changes
        $this->assertNull($settings->auto_reply_text);
        $this->assertSame([45, 4], [$settings->eta_fallback_minutes, $settings->stop_minutes]);

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['auto_reply_keywords' => [' Paket Dimana ', '', 'paket dimana']])->assertOk();
        $this->assertSame(['paket dimana'], TenantWaSetting::forMerchant($merchant->id)->auto_reply_keywords);
    }

    public function test_flagged_chats_are_listed_and_can_be_marked_handled(): void
    {
        [$merchant, $owner] = $this->shop();
        [, $otherOwner] = $this->merchantWithWhatsApp([], '2222', 'secret-b');
        Http::fake();
        $this->ask('sampai mana?');
        $chat = $this->chat();

        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')
            ->assertOk()->assertJsonPath('data.0.wa_id', self::CUSTOMER)
            ->assertJsonPath('data.0.questions.0.reason', 'no_active_order')->assertJsonPath('data.0.questions.0.body', 'sampai mana?');
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertJsonPath('data.attention_count', 1);
        $this->actingAs($otherOwner)->getJson('/api/v1/whatsapp/attention')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($otherOwner)->postJson("/api/v1/whatsapp/conversations/{$chat->id}/resolve")->assertNotFound();

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/conversations/{$chat->id}/resolve")->assertNoContent();
        $this->assertFalse($chat->fresh()->needs_attention);
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertJsonPath('data.attention_count', 0);
    }
}
