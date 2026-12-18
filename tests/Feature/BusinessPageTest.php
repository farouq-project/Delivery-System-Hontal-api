<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\Product;
use App\Models\User;
use App\Models\WaAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The public business page: off until the owner publishes it, only the chosen details, no customer data. */
class BusinessPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.dashboard_url' => 'https://app.hontal.id']); // production's FRONTEND_URL
    }

    private function shop(string $name = 'Toko Telur Sejahtera'): array
    {
        $merchant = Merchant::factory()->create(['company_name' => $name, 'phone' => '081234567890', 'email' => \Illuminate\Support\Str::slug($name) . '@example.com', 'address' => 'Jl. Merdeka 1, Bandung']);
        MerchantSetting::create(['merchant_id' => $merchant->id, 'working_hours_start' => '07:00:00', 'working_hours_end' => '17:00:00',
                                 'working_days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], 'operating_region' => 'Bandung', 'business_category' => 'distributor telur']);
        Product::create(['merchant_id' => $merchant->id, 'name' => 'Telur Omega 1 kg', 'base_unit' => 'kg', 'is_active' => true]);
        Product::create(['merchant_id' => $merchant->id, 'name' => 'Produk Lama', 'base_unit' => 'pcs', 'is_active' => false]);
        Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Pelanggan Rahasia', 'phone' => '081299998888',
                          'default_address' => 'Jl. Rumah Pelanggan 9', 'vip_level' => 'standard', 'is_active' => true]);
        $owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $merchant->id]);
        return [$merchant, $owner];
    }

    public function test_unpublished_by_default_and_publishing_shows_the_chosen_details_only(): void
    {
        [$merchant, $owner] = $this->shop();

        $res = $this->actingAs($owner)->getJson('/api/v1/business-page')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.slug', 'toko-telur-sejahtera')
            ->assertJsonPath('data.url', 'https://app.hontal.id/toko/toko-telur-sejahtera')
            ->assertJsonPath('data.preview.name', 'Toko Telur Sejahtera');
        $this->assertSame(0, \App\Models\MerchantPublicPage::count()); // looking does not save anything
        $this->getJson('/api/v1/public/business-pages/toko-telur-sejahtera')->assertNotFound();

        $this->actingAs($owner)->putJson('/api/v1/business-page', ['enabled' => true, 'description' => 'Telur segar setiap hari.', 'show_email' => false])
            ->assertOk()->assertJsonPath('data.enabled', true);

        $public = $this->getJson('/api/v1/public/business-pages/toko-telur-sejahtera')->assertOk()
            ->assertJsonPath('data.name', 'Toko Telur Sejahtera')
            ->assertJsonPath('data.description', 'Telur segar setiap hari.')
            ->assertJsonPath('data.phone', '+62 812-3456-7890')
            ->assertJsonPath('data.whatsapp', '6281234567890')
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.address', 'Jl. Merdeka 1, Bandung')
            ->assertJsonPath('data.hours', 'Senin–Sabtu, 07.00–17.00')
            ->assertJsonPath('data.products', ['Telur Omega 1 kg']);
        $body = $public->getContent();
        $this->assertStringNotContainsString('Pelanggan Rahasia', $body);
        $this->assertStringNotContainsString('081299998888', $body);

        // Unpublished again: gone
        $this->actingAs($owner)->putJson('/api/v1/business-page', ['enabled' => false])->assertOk();
        $this->getJson('/api/v1/public/business-pages/toko-telur-sejahtera')->assertNotFound();
    }

    public function test_the_connected_whatsapp_number_is_preferred_and_details_can_be_hidden(): void
    {
        [$merchant, $owner] = $this->shop();
        WaAccount::create(['merchant_id' => $merchant->id, 'phone_number_id' => '1', 'access_token' => 't', 'status' => 'active', 'display_phone_number' => '+62 851-1111-2222']);
        $this->actingAs($owner)->putJson('/api/v1/business-page', ['enabled' => true, 'show_address' => false, 'show_products' => false, 'show_hours' => false])->assertOk();

        $this->getJson('/api/v1/public/business-pages/toko-telur-sejahtera')->assertOk()
            ->assertJsonPath('data.whatsapp', '6285111112222')
            ->assertJsonPath('data.address', null)->assertJsonPath('data.hours', null)->assertJsonPath('data.products', [])
            ->assertJsonPath('data.description', 'Distributor telur di Bandung. Pesan dengan mudah lewat WhatsApp.');
    }

    public function test_page_names_are_checked_and_unique(): void
    {
        [, $ownerA] = $this->shop('Toko A');
        [, $ownerB] = $this->shop('Toko B');
        $this->actingAs($ownerA)->putJson('/api/v1/business-page', ['enabled' => true, 'slug' => 'Telur-Murah'])->assertOk()->assertJsonPath('data.slug', 'telur-murah');

        $this->actingAs($ownerB)->putJson('/api/v1/business-page', ['slug' => 'telur-murah'])->assertStatus(422);
        foreach (['admin', 'ab', 'bad slug', '-start', 'toko'] as $bad) {
            $this->actingAs($ownerB)->putJson('/api/v1/business-page', ['slug' => $bad])->assertStatus(422);
        }
        // Each owner only ever changes their own page
        $this->actingAs($ownerB)->putJson('/api/v1/business-page', ['enabled' => true])->assertOk()->assertJsonPath('data.slug', 'toko-b');
        $this->getJson('/api/v1/public/business-pages/telur-murah')->assertOk()->assertJsonPath('data.name', 'Toko A');
        $this->getJson('/api/v1/public/business-pages/toko-b')->assertOk()->assertJsonPath('data.name', 'Toko B');

        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $ownerA->merchant_id]);
        $this->actingAs($dispatcher)->putJson('/api/v1/business-page', ['enabled' => false])->assertForbidden();
    }

    public function test_the_whatsapp_signup_is_prefilled_with_the_published_page(): void
    {
        [, $owner] = $this->shop();
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertOk()
            ->assertJsonPath('data.signup.prefill.name', 'Toko Telur Sejahtera')
            ->assertJsonPath('data.signup.prefill.email', 'toko-telur-sejahtera@example.com')
            ->assertJsonPath('data.signup.prefill.country', 'ID')
            ->assertJsonMissingPath('data.signup.prefill.website');

        $this->actingAs($owner)->putJson('/api/v1/business-page', ['enabled' => true])->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertOk()
            ->assertJsonPath('data.signup.prefill.website', 'https://app.hontal.id/toko/toko-telur-sejahtera');
    }
}
