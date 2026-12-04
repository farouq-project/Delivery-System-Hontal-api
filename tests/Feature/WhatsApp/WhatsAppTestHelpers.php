<?php

namespace Tests\Feature\WhatsApp;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaTemplate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait WhatsAppTestHelpers
{
    protected const GRAPH = 'https://graph.facebook.com/*';

    protected function bootWhatsApp(): void
    {
        // Jobs run straight away in tests; production uses the database queue
        config(['whatsapp.queue_connection' => 'sync', 'whatsapp.tracking_base_url' => 'https://app.test']);
    }

    protected function fakeGraphOk(string $wamid = 'wamid.TEST1'): void
    {
        Http::fake([self::GRAPH => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '6281200001234']], 'messages' => [['id' => $wamid]]])]);
    }

    protected function merchantWithWhatsApp(array $settings = [], string $phoneNumberId = '1111', ?string $appSecret = 'secret-a'): array
    {
        $merchant = Merchant::factory()->create();
        $owner    = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $merchant->id]);
        TenantWaSetting::create(array_merge([
            'merchant_id' => $merchant->id, 'enabled' => true, 'notify_assigned' => true, 'notify_arriving' => true,
            'notify_delivered' => true, 'notify_failed' => true, 'eta_minutes' => 5, 'avg_speed_kmh' => 20,
        ], $settings));
        $account = WaAccount::create([
            'merchant_id' => $merchant->id, 'phone_number_id' => $phoneNumberId, 'waba_id' => '9999',
            'access_token' => 'token-' . $phoneNumberId, 'app_secret' => $appSecret, 'status' => 'active',
        ]);
        // The customer templates as submitted to Meta (no buttons); the admin alerts are added where a test needs them
        foreach (WaTemplate::PRESETS as $name => [$event, $params]) {
            if (!str_ends_with($event, '_admin')) {
                $this->template($merchant, $name, $event, $params, $account->id);
            }
        }
        return [$merchant, $owner, $account];
    }

    protected function template(Merchant $merchant, string $name, string $event, array $params, ?int $accountId = null, ?string $button = null): WaTemplate
    {
        return WaTemplate::create([
            'merchant_id' => $merchant->id, 'wa_account_id' => $accountId, 'name' => $name, 'language' => 'id',
            'event' => $event, 'parameters' => $params, 'button_url_parameter' => $button,
            'body_text' => implode(' ', array_map(fn ($i) => 'teks {{' . ($i + 1) . '}}', array_keys($params))) . ' selesai.', 'is_active' => true,
        ]);
    }

    protected function adminTemplate(Merchant $merchant): WaTemplate
    {
        [$event, $params] = WaTemplate::PRESETS['hontal_kendala_admin'];
        return $this->template($merchant, 'hontal_kendala_admin', $event, $params);
    }

    protected function questionTemplate(Merchant $merchant): WaTemplate
    {
        [$event, $params] = WaTemplate::PRESETS['hontal_pertanyaan_admin'];
        return $this->template($merchant, 'hontal_pertanyaan_admin', $event, $params);
    }

    protected function driverFor(Merchant $merchant, array $extra = []): Driver
    {
        return Driver::create(array_merge([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'driver_name' => 'Asep', 'phone' => '0800',
            'vehicle_plate' => 'D 1 AB', 'status' => 'available',
        ], $extra));
    }

    protected function orderFor(Merchant $merchant, array $extra = []): DeliveryOrder
    {
        return DeliveryOrder::factory()->create(array_merge([
            'merchant_id' => $merchant->id, 'product_name' => 'Galon x1', 'status' => 'pending',
            'customer_name' => 'Ibu Sari', 'customer_phone' => '0812-0000-1234', 'order_number' => 'ORD-' . Str::upper(Str::random(6)),
        ], $extra));
    }
}
