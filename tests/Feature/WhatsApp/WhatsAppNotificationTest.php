<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaMessage;
use App\Services\OrderService;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppNotificationTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    private function messages()
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();
    }

    public function test_assigning_a_driver_sends_the_template_with_the_tracking_link(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $driver = $this->driverFor($merchant, ['driver_name' => 'Asep Saepudin']);
        $order  = $this->orderFor($merchant);
        $this->fakeGraphOk('wamid.ASSIGNED');

        app(OrderService::class)->transition($order, 'assigned', $owner, ['driver_id' => $driver->id]);

        $order->refresh();
        $message = $this->messages()->sole();
        $this->assertSame('assigned', $message->event);
        $this->assertSame('sent', $message->status);
        $this->assertSame('wamid.ASSIGNED', $message->wamid);
        $this->assertSame('6281200001234', $message->wa_id);
        $this->assertNotNull($order->tracking_token);
        $this->assertStringContainsString($order->tracking_token, $message->body);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1111/messages')
            && $r->hasHeader('Authorization', 'Bearer token-1111')
            && $r['to'] === '6281200001234'
            && $r['template']['name'] === 'hontal_pesanan_dikirim'
            && $r['template']['components'][0]['parameters'][0]['text'] === 'Ibu Sari'
            && $r['template']['components'][0]['parameters'][2]['text'] === 'Asep Saepudin'
            && $r['template']['components'][1]['sub_type'] === 'url'
            && $r['template']['components'][1]['parameters'][0]['text'] === $order->tracking_token);
    }

    public function test_delivery_and_failure_send_their_own_templates(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['notify_assigned' => false]);
        $delivered = $this->orderFor($merchant, ['status' => 'in_progress']);
        $failed    = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($delivered, 'delivered', $owner);
        app(OrderService::class)->transition($failed, 'failed', $owner, ['reason' => 'Toko tutup']);

        $this->assertSame(['delivered', 'failed'], $this->messages()->pluck('event')->all());
        // the customer never sees the driver's own words, only the friendly wording
        Http::assertSent(fn (Request $r) => $r['template']['name'] === 'hontal_pengiriman_kendala'
            && $r['template']['components'][0]['parameters'][1]['text'] === \App\Services\WhatsApp\FailureReasons::DEFAULTS['other']);
    }

    public function test_nothing_is_sent_or_logged_while_whatsapp_is_off(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['enabled' => false]);
        $order = $this->orderFor($merchant);
        Http::fake();

        app(OrderService::class)->transition($order, 'assigned', $owner);
        app(OrderService::class)->transition($order, 'delivered', $owner);

        Http::assertNothingSent();
        $this->assertCount(0, $this->messages());
    }

    public function test_an_event_switched_off_is_not_sent(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['notify_assigned' => false]);
        $order = $this->orderFor($merchant);
        Http::fake();

        app(OrderService::class)->transition($order, 'assigned', $owner);

        Http::assertNothingSent();
        $this->assertCount(0, $this->messages());
    }

    public function test_each_event_is_sent_once_per_order(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($order, 'assigned', $owner);
        app(OrderService::class)->transition($order, 'pending', $owner);
        app(OrderService::class)->transition($order, 'assigned', $owner);

        $this->assertCount(1, $this->messages());
        Http::assertSentCount(1);
    }

    public function test_saving_an_order_without_a_status_change_sends_nothing(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant, ['status' => 'assigned']);
        Http::fake();

        $order->update(['delivery_notes' => 'Pagar hijau']);
        $order->update(['status' => 'assigned']);

        Http::assertNothingSent();
        $this->assertCount(0, $this->messages());
    }

    public function test_a_rolled_back_status_change_sends_nothing(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant);
        Http::fake();

        try {
            DB::transaction(function () use ($order, $owner) {
                app(OrderService::class)->transition($order, 'assigned', $owner);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        Http::assertNothingSent();
        $this->assertCount(0, $this->messages());
    }

    public function test_kirim_orders_are_not_notified(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant, ['delivery_type' => 'hontal_kirim']);
        Http::fake();

        app(OrderService::class)->transition($order, 'assigned', $owner);

        Http::assertNothingSent();
        $this->assertCount(0, $this->messages());
    }

    public function test_an_order_without_a_valid_number_is_logged_as_skipped(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant, ['customer_phone' => '123']);
        Http::fake();

        app(OrderService::class)->transition($order, 'assigned', $owner);

        Http::assertNothingSent();
        $this->assertSame('skipped', $this->messages()->sole()->status);
    }

    public function test_an_error_a_retry_cannot_fix_fails_the_message_once(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant);
        Http::fake([self::GRAPH => Http::response(['error' => ['message' => 'Message undeliverable', 'code' => 131026]], 400)]);

        app(OrderService::class)->transition($order, 'assigned', $owner);

        $message = $this->messages()->sole();
        $this->assertSame('failed', $message->status);
        $this->assertSame('131026', $message->error_code);
        Http::assertSentCount(1);
        $this->assertSame('assigned', $order->fresh()->status); // the status change itself is unaffected
    }

    public function test_rate_limits_are_retried_with_growing_waits(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant, ['customer_phone' => '123']); // logs a row without sending
        $message = $this->messages()->first() ?? null;
        $this->assertNull($message);

        $message = WaMessage::create([
            'merchant_id' => $merchant->id, 'wa_account_id' => \App\Models\WaAccount::activeFor($merchant->id)->id,
            'order_id' => $order->id, 'direction' => 'outbound', 'event' => 'assigned', 'type' => 'template',
            'payload' => WhatsAppClient::templatePayload('6281200001234', 'x', 'id'), 'status' => 'queued',
        ]);
        Http::fake([self::GRAPH => Http::response(['error' => ['message' => 'Rate limit hit', 'code' => 130429]], 429)]);
        $job = new SendWhatsAppMessage($message->id);

        $this->assertSame(5, $job->tries);
        $this->assertSame([30, 120, 600, 1800], $job->backoff());
        try {
            $job->handle(app(WhatsAppClient::class));
            $this->fail('A retryable error should be thrown so the queue retries it.');
        } catch (WhatsAppApiException $e) {
            $this->assertTrue($e->retryable);
        }
        $this->assertSame('queued', $message->fresh()->status);
        $this->assertSame('130429', $message->fresh()->error_code);

        $job->failed($e); // after the last attempt
        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_the_job_uses_the_whatsapp_queue_and_waits_for_commit(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        $job = new SendWhatsAppMessage(1);

        $this->assertSame('database', $job->connection);
        $this->assertSame('whatsapp', $job->queue);
        $this->assertTrue($job->afterCommit);
    }

    public function test_settings_default_to_everything_off(): void
    {
        $settings = TenantWaSetting::forMerchant(\App\Models\Merchant::factory()->create()->id);

        foreach (TenantWaSetting::EVENTS as $event) {
            $this->assertFalse($settings->allows($event));
        }
        $this->assertSame(5, $settings->eta_minutes);
    }
}
