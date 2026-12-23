<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaAdReferral;
use App\Models\WaMessage;
use App\Services\FeatureManager;
use App\Services\WhatsApp\AdReferrals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Click-to-WhatsApp ads: kept from the webhook and counted per ad for BI Marketing */
class AdReferralsTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const AD = ['source_url' => 'https://fb.me/ad1', 'source_id' => '120200001', 'source_type' => 'ad', 'headline' => 'Telur segar promo',
        'body' => 'Pesan sekarang', 'media_type' => 'image', 'ctwa_clid' => 'clid-1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        Http::fake(['*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT']]])]);
    }

    private function deliver(array $messages): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [['field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111', 'display_phone_number' => '6285100000001'], 'messages' => $messages]]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function message(string $from, string $id, ?array $referral = null): array
    {
        return array_filter(['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text',
            'text' => ['body' => 'Halo kak, mau pesan'], 'referral' => $referral]);
    }

    private function order(Merchant $merchant, ?Customer $customer, string $phone, float $value, string $status, \Carbon\Carbon $at): void
    {
        $o = DeliveryOrder::factory()->create(['merchant_id' => $merchant->id, 'customer_id' => $customer?->id, 'customer_phone' => $phone,
            'order_value' => $value, 'status' => $status]);
        DeliveryOrder::withoutGlobalScopes()->whereKey($o->id)->update(['created_at' => $at]);
    }

    public function test_the_ad_of_a_first_message_is_kept_once_and_only_from_ads(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['enabled' => false]); // kept with every switch off
        $this->deliver([$this->message('6281211110001', 'wamid.A1', self::AD)]);
        $this->deliver([$this->message('6281211110001', 'wamid.A1', self::AD)]); // Meta sends it again
        $this->deliver([$this->message('6281211110002', 'wamid.A2')]);           // not from an ad

        $r = WaAdReferral::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame([(int) $merchant->id, '6281211110001', '120200001', 'ad', 'Telur segar promo', 'https://fb.me/ad1', 'clid-1'],
            [(int) $r->merchant_id, $r->wa_id, $r->source_id, $r->source_type, $r->headline, $r->source_url, $r->ctwa_clid]);
        $this->assertNotNull($r->wa_message_id);
    }

    public function test_the_report_counts_chats_customers_orders_and_revenue_per_ad(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->travelTo(now()->subDays(10));
        $this->deliver([$this->message('6281211110001', 'wamid.B1', self::AD)]);                          // becomes a new customer and orders
        $this->deliver([$this->message('6281211110002', 'wamid.B2', self::AD)]);                          // an existing customer, orders late
        $this->deliver([$this->message('6281211110003', 'wamid.B3', ['source_id' => '120200002', 'source_type' => 'ad', 'headline' => 'Gratis ongkir'])]);
        $this->travelBack();
        $chatAt = now()->subDays(10);

        $new = Customer::factory()->create(['merchant_id' => $merchant->id, 'phone' => '081211110001']);
        $old = Customer::factory()->create(['merchant_id' => $merchant->id, 'phone' => '081211110002']);
        Customer::withoutGlobalScopes()->whereKey($old->id)->update(['created_at' => now()->subYear()]);
        $this->order($merchant, $new, '081211110001', 60000, 'delivered', $chatAt->copy()->addDays(1));
        $this->order($merchant, $new, '081211110001', 30000, 'cancelled', $chatAt->copy()->addDays(2)); // left out
        $this->order($merchant, $old, '081211110002', 50000, 'delivered', $chatAt->copy()->addDays(8));  // after the 7 days
        $this->order($merchant, null, '0812-1111-0003', 25000, 'pending', $chatAt->copy()->addHours(3)); // typed without a customer record

        // Another merchant's ad chats never count here
        $other = Merchant::factory()->create();
        WaAdReferral::create(['merchant_id' => $other->id, 'wa_id' => '6281211119999', 'source_id' => '120200001', 'received_at' => $chatAt]);

        $report = app(AdReferrals::class)->report((int) $merchant->id, now()->subDays(30), now());
        $ads = collect($report['ads'])->keyBy('source_id');
        $this->assertSame(['chats' => 2, 'customers' => 2, 'new_customers' => 1, 'orders' => 1, 'revenue' => 60000.0, 'conversion' => 50.0],
            collect($ads['120200001'])->only(['chats', 'customers', 'new_customers', 'orders', 'revenue', 'conversion'])->all());
        $this->assertSame(['Gratis ongkir', 1, 1, 25000.0], [$ads['120200002']['headline'], $ads['120200002']['chats'], $ads['120200002']['orders'], $ads['120200002']['revenue']]);
        $this->assertSame(['chats' => 3, 'customers' => 2, 'new_customers' => 1, 'orders' => 2, 'revenue' => 85000.0], $report['totals']);

        // BI Marketing: the owner with Business Intelligence on; a dispatcher cannot
        app(FeatureManager::class)->enable($merchant, 'business_intelligence');
        $this->actingAs($owner)->getJson('/api/v1/bi/growth/whatsapp-ads?days=30')->assertOk()
            ->assertJsonPath('data.totals.chats', 3)->assertJsonPath('data.attribution_days', 7);
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->actingAs($dispatcher)->getJson('/api/v1/bi/growth/whatsapp-ads')->assertForbidden();
    }

    public function test_ads_in_messages_stored_before_are_found_once_and_go_with_delete_all(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->deliver([$this->message('6281211110001', 'wamid.C1')]);
        WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', 'wamid.C1')->first()
            ->forceFill(['payload' => $this->message('6281211110001', 'wamid.C1', self::AD)])->save(); // as stored before ads were tracked
        WaAdReferral::withoutGlobalScope(MerchantScope::class)->delete();

        Artisan::call('whatsapp:ad-referrals');
        Artisan::call('whatsapp:ad-referrals');
        $this->assertSame(1, WaAdReferral::withoutGlobalScope(MerchantScope::class)->count());

        $merchant->update(['company_name' => 'Toko Contoh']);
        $this->actingAs($owner)->postJson('/api/v1/chat-data/delete-all', ['confirm' => 'Toko Contoh'])->assertOk();
        $this->assertSame(0, WaAdReferral::withoutGlobalScope(MerchantScope::class)->count());
    }
}
