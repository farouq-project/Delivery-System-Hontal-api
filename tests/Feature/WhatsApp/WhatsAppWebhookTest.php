<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Customer;
use App\Models\Scopes\MerchantScope;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    private function deliver(array $payload, string $secret)
    {
        $raw = json_encode($payload);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret),
        ], $raw);
    }

    private function change(string $phoneNumberId, array $value): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId]] + $value,
        ]]]]];
    }

    private function sentMessage($merchant, $account, string $wamid): WaMessage
    {
        return WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'direction' => 'outbound',
            'event' => 'assigned', 'type' => 'template', 'wamid' => $wamid, 'status' => 'sent', 'sent_at' => now()]);
    }

    public function test_verification_handshake(): void
    {
        [, , $account] = $this->merchantWithWhatsApp();

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=' . $account->webhook_verify_token . '&hub.challenge=12345')
            ->assertOk()->assertSee('12345');
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();

        config(['whatsapp.verify_token' => 'platform-token']);
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=platform-token&hub.challenge=777')->assertOk()->assertSee('777');
    }

    public function test_status_updates_move_forward_only(): void
    {
        [$merchant, , $account] = $this->merchantWithWhatsApp();
        $message = $this->sentMessage($merchant, $account, 'wamid.A');
        $status = fn ($s) => $this->change('1111', ['statuses' => [['id' => 'wamid.A', 'status' => $s, 'timestamp' => (string) now()->timestamp]]]);

        $this->deliver($status('read'), 'secret-a')->assertOk();
        $this->deliver($status('delivered'), 'secret-a')->assertOk();

        $message->refresh();
        $this->assertSame('read', $message->status);
        $this->assertNotNull($message->read_at);
        $this->assertNotNull($message->delivered_at);
    }

    public function test_a_failed_status_keeps_the_error(): void
    {
        [$merchant, , $account] = $this->merchantWithWhatsApp();
        $message = $this->sentMessage($merchant, $account, 'wamid.F');

        $this->deliver($this->change('1111', ['statuses' => [['id' => 'wamid.F', 'status' => 'failed', 'timestamp' => (string) now()->timestamp,
            'errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'error_data' => ['details' => 'More than 24 hours']]]]]]), 'secret-a')->assertOk();

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('131047', $message->error_code);
    }

    public function test_a_bad_signature_is_rejected(): void
    {
        [$merchant, , $account] = $this->merchantWithWhatsApp();
        $message = $this->sentMessage($merchant, $account, 'wamid.B');

        $this->deliver($this->change('1111', ['statuses' => [['id' => 'wamid.B', 'status' => 'delivered']]]), 'not-the-secret')->assertStatus(401);

        $this->assertSame('sent', $message->fresh()->status);
    }

    public function test_the_platform_app_secret_is_used_when_the_account_has_none(): void
    {
        config(['whatsapp.app_secret' => 'platform-secret']);
        [$merchant, , $account] = $this->merchantWithWhatsApp([], '2222', null);
        $message = $this->sentMessage($merchant, $account, 'wamid.P');

        $this->deliver($this->change('2222', ['statuses' => [['id' => 'wamid.P', 'status' => 'delivered']]]), 'platform-secret')->assertOk();

        $this->assertSame('delivered', $message->fresh()->status);
    }

    public function test_a_merchants_number_cannot_touch_another_merchants_messages(): void
    {
        [$merchantA, , $accountA] = $this->merchantWithWhatsApp([], '1111', 'secret-a');
        $this->merchantWithWhatsApp([], '3333', 'secret-b');
        $message = $this->sentMessage($merchantA, $accountA, 'wamid.ONLY-A');

        $this->deliver($this->change('3333', ['statuses' => [['id' => 'wamid.ONLY-A', 'status' => 'read']]]), 'secret-b')->assertOk();

        $this->assertSame('sent', $message->fresh()->status);
    }

    public function test_an_incoming_message_opens_a_conversation_linked_to_the_customer(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        $customer = Customer::factory()->create(['merchant_id' => $merchant->id, 'phone' => '0812-0000-1234']);
        $payload = $this->change('1111', [
            'contacts' => [['wa_id' => '6281200001234', 'profile' => ['name' => 'Sari']]],
            'messages' => [['from' => '6281200001234', 'id' => 'wamid.IN1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Sudah sampai mana?']]],
        ]);

        $this->deliver($payload, 'secret-a')->assertOk();
        $this->deliver($payload, 'secret-a')->assertOk(); // Meta may repeat an event

        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame($customer->id, $conversation->customer_id);
        $this->assertSame('Sari', $conversation->profile_name);
        $this->assertTrue($conversation->windowOpen());
        $this->assertSame(1, $conversation->unread_count);
        $inbound = WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'inbound')->sole();
        $this->assertSame('Sudah sampai mana?', $inbound->body);
        $this->assertSame('received', $inbound->status);
    }
}
