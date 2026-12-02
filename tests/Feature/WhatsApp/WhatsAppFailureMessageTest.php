<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\OrderService;
use App\Services\WhatsApp\FailureReasons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppFailureMessageTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    private function failWith(string $reason, array $settings = []): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp(['notify_assigned' => false] + $settings);
        $order = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->fakeGraphOk();
        app(OrderService::class)->transition($order, 'failed', $owner, ['reason' => $reason]);
        return [$merchant, $order, $account];
    }

    private function customerText(): string
    {
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'failed')->sole();
        return $message->payload['template']['components'][0]['parameters'][1]['text'];
    }

    public function test_the_drivers_reason_is_replaced_by_customer_friendly_text(): void
    {
        $this->failWith('Customer refused');

        $this->assertSame(FailureReasons::DEFAULTS['refused'], $this->customerText());
        Http::assertNotSent(fn (Request $r) => str_contains(json_encode($r->data()), 'Customer refused'));
    }

    public function test_indonesian_reasons_from_the_android_app_are_recognised(): void
    {
        $this->assertSame('customer_unavailable', FailureReasons::classify('Pelanggan tidak ada di rumah'));
        $this->assertSame('address_not_found', FailureReasons::classify('Alamat tidak ditemukan'));
        $this->assertSame('refused', FailureReasons::classify('Pelanggan menolak'));
        $this->assertSame('item_damaged', FailureReasons::classify('Barang rusak'));
        $this->assertSame('other', FailureReasons::classify('Lainnya'));
        $this->assertSame('customer_unavailable', FailureReasons::classify('Customer not home'));
    }

    public function test_free_text_falls_back_to_the_generic_wording(): void
    {
        $this->failWith('Pagar terkunci dan anjingnya galak, pelanggan marah-marah');

        $this->assertSame(FailureReasons::DEFAULTS['other'], $this->customerText());
    }

    public function test_the_merchants_own_wording_is_used(): void
    {
        $this->failWith('Address not found', ['failure_messages' => ['address_not_found' => 'alamat Anda belum lengkap, mohon kirim titik lokasi']]);

        $this->assertSame('alamat Anda belum lengkap, mohon kirim titik lokasi', $this->customerText());
    }

    public function test_the_admin_number_gets_an_alert_with_the_drivers_words(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['notify_assigned' => false, 'admin_wa_number' => '0813-9999-0000'], '4444');
        WaTemplate::create(['merchant_id' => $merchant->id, 'name' => 'hontal_kendala_admin', 'language' => 'id', 'event' => 'failed_admin',
            'parameters' => ['order_number', 'driver_name', 'failure_detail'], 'is_active' => true]);
        $owner = \App\Models\User::where('merchant_id', $merchant->id)->first();
        $order = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($order, 'failed', $owner, ['reason' => 'Customer refused, said wrong item']);
        app(OrderService::class)->transition($order, 'in_progress', $owner);
        app(OrderService::class)->transition($order, 'failed', $owner, ['reason' => 'Again']);

        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();
        $this->assertSame(['failed', 'failed_admin'], $messages->pluck('event')->all()); // once each
        $admin = $messages->last();
        $this->assertSame('6281399990000', $admin->wa_id);
        $this->assertSame('Customer refused, said wrong item', $admin->payload['template']['components'][0]['parameters'][2]['text']);
        Http::assertSentCount(2);
    }

    public function test_no_admin_alert_without_an_admin_number(): void
    {
        [$merchant] = $this->failWith('Customer not home');

        $this->assertSame(['failed'], WaMessage::withoutGlobalScope(MerchantScope::class)->pluck('event')->all());
    }

    public function test_customer_templates_cannot_use_the_drivers_words(): void
    {
        [, $owner] = $this->merchantWithWhatsApp();

        $this->actingAs($owner)->postJson('/api/v1/whatsapp/templates', [
            'name' => 'leaky', 'language' => 'id', 'event' => 'failed', 'parameters' => ['order_number', 'failure_detail'],
        ])->assertStatus(422)->assertJsonValidationErrors('parameters.1');

        $this->actingAs($owner)->postJson('/api/v1/whatsapp/templates', [
            'name' => 'admin_alert', 'language' => 'id', 'event' => 'failed_admin', 'parameters' => ['order_number', 'failure_detail'],
        ])->assertCreated();
    }

    public function test_settings_validate_the_admin_number_and_reason_codes(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['admin_wa_number' => '12'])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['failure_messages' => ['made_up' => 'x']])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', [
            'admin_wa_number' => '0813-9999-0000', 'failure_messages' => ['refused' => 'pesanan dibatalkan penerima', 'other' => ''],
        ])->assertOk()->assertJsonPath('data.settings.failure_messages.refused', 'pesanan dibatalkan penerima')
          ->assertJsonCount(5, 'data.failure_reasons');

        $settings = TenantWaSetting::forMerchant($merchant->id);
        $this->assertSame('0813-9999-0000', $settings->admin_wa_number);
        $this->assertSame(['refused' => 'pesanan dibatalkan penerima'], $settings->failure_messages); // empty texts dropped
    }

    public function test_tracking_links_use_the_configured_base_url(): void
    {
        config(['whatsapp.tracking_base_url' => 'https://lacak.tokoku.id']);
        [$merchant, $owner] = $this->merchantWithWhatsApp(['notify_assigned' => false]);
        WaTemplate::withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('event', 'delivered')
            ->update(['parameters' => json_encode(['order_number', 'tracking_url'])]);
        $order = $this->orderFor($merchant, ['status' => 'in_progress']);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($order, 'delivered', $owner);

        Http::assertSent(fn (Request $r) => $r['template']['components'][0]['parameters'][1]['text']
            === 'https://lacak.tokoku.id/track/' . $order->fresh()->tracking_token);
    }
}
