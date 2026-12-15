<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantFeature;
use App\Models\MerchantSubscription;
use App\Models\Product;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaOnboarding;
use App\Models\WaTemplate;
use App\Services\ReviewTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The Meta App Review tenant: isolated, idempotent, resettable, and blind to every other merchant. */
class ReviewTenantTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Review-Pass-2026!x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->env(['REVIEWER_EMAIL' => 'reviewer@hontal.id', 'REVIEWER_PASSWORD' => self::PASSWORD, 'DEMO_CUSTOMER_PHONE' => '0812-0000-1111']);
    }

    protected function tearDown(): void
    {
        $this->env(['REVIEWER_EMAIL' => null, 'REVIEWER_PASSWORD' => null, 'DEMO_CUSTOMER_PHONE' => null]);
        parent::tearDown();
    }

    private function env(array $values): void
    {
        foreach ($values as $key => $value) {
            $value === null ? putenv($key) : putenv("{$key}={$value}");
        }
    }

    /** A real client with its own customers, order, driver and WhatsApp number */
    private function realClient(): array
    {
        $merchant = Merchant::factory()->create(['company_name' => 'Real Client']);
        $customer = Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Pelanggan Asli',
                                      'phone' => '081299990000', 'default_address' => 'Jl. Asli 1', 'vip_level' => 'standard', 'is_active' => true]);
        $order = DeliveryOrder::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_id' => $customer->id,
                                        'order_number' => 'ORD-REAL-0001', 'customer_name' => 'Pelanggan Asli', 'delivery_address' => 'Jl. Asli 1',
                                        'product_name' => 'Barang', 'order_value' => 10000, 'status' => 'pending', 'requested_delivery_date' => now()->toDateString()]);
        $driver = Driver::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'driver_name' => 'Driver Asli', 'phone' => '0811',
                                  'vehicle_plate' => 'B 1 A', 'status' => 'available', 'is_active' => true]);
        $account = WaAccount::create(['merchant_id' => $merchant->id, 'phone_number_id' => '4444', 'waba_id' => '5555', 'access_token' => 't', 'status' => 'active']);
        return compact('merchant', 'customer', 'order', 'driver', 'account');
    }

    private function counts(int $merchantId): array
    {
        return [
            Customer::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
            Driver::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
            Product::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
            DeliveryOrder::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
        ];
    }

    public function test_create_reviewer_builds_an_isolated_tenant_and_is_idempotent(): void
    {
        $real = $this->realClient();
        $this->artisan('hontal:create-reviewer')->assertSuccessful()->doesntExpectOutputToContain(self::PASSWORD);

        $merchant = Merchant::where('slug', ReviewTenant::SLUG)->sole();
        $this->assertSame(ReviewTenant::NAME, $merchant->company_name);
        $owner = User::where('email', 'reviewer@hontal.id')->sole();
        $this->assertSame(['merchant_owner', (int) $merchant->id, true], [$owner->role, (int) $owner->merchant_id, (bool) $owner->is_active]);
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->password));

        $features = MerchantFeature::where('merchant_id', $merchant->id)->where('is_enabled', true)->pluck('feature')->all();
        $this->assertEqualsCanonicalizing(ReviewTenant::FEATURES, $features);
        $this->assertNotContains('hontal_kirim', $features);
        $sub = MerchantSubscription::where('merchant_id', $merchant->id)->sole();
        $this->assertSame('active', $sub->status);
        $this->assertTrue($sub->expires_at->between(now()->addMonths(12)->subDay(), now()->addMonths(12)->addDay()));
        $this->assertNull($sub->next_invoice_date);
        $this->assertNull(WaAccount::activeFor($merchant->id)); // not connected

        $this->assertSame([5, 1, 3, 3], $this->counts($merchant->id));
        $phones = Customer::withoutGlobalScopes()->where('merchant_id', $merchant->id)->orderBy('id')->pluck('phone')->all();
        $this->assertSame('081200001111', $phones[0]); // the owner's own test phone
        foreach (array_slice($phones, 1) as $fake) {
            $this->assertStringStartsWith('0800', $fake);
        }
        $orders = DeliveryOrder::withoutGlobalScopes()->where('merchant_id', $merchant->id)->get();
        $this->assertEqualsCanonicalizing(['pending', 'assigned', 'delivered'], $orders->pluck('status')->all());
        $this->assertNotContains('081200001111', $orders->pluck('customer_phone')->all()); // no seeded order can message the real phone

        // Again: same tenant, same data, nothing duplicated; the real client untouched
        $this->artisan('hontal:create-reviewer')->assertSuccessful();
        $this->assertSame(1, Merchant::where('slug', ReviewTenant::SLUG)->count());
        $this->assertSame(1, User::where('email', 'reviewer@hontal.id')->count());
        $this->assertSame([5, 1, 3, 3], $this->counts($merchant->id));
        $this->assertSame([1, 1, 0, 1], $this->counts($real['merchant']->id));
    }

    public function test_without_a_password_it_warns_and_nobody_can_sign_in(): void
    {
        $this->env(['REVIEWER_PASSWORD' => null]);
        $this->artisan('hontal:create-reviewer')->expectsOutputToContain('REVIEWER_PASSWORD is not set')->assertSuccessful();
        $this->postJson('/api/v1/auth/login', ['email' => 'reviewer@hontal.id', 'password' => ''])->assertStatus(422);

        // Running it again with the password makes the account usable
        $this->env(['REVIEWER_PASSWORD' => self::PASSWORD]);
        $this->artisan('hontal:create-reviewer')->assertSuccessful();
        $this->postJson('/api/v1/auth/login', ['email' => 'reviewer@hontal.id', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_it_never_takes_over_another_account_or_merchant(): void
    {
        $real = $this->realClient();
        User::factory()->create(['email' => 'reviewer@hontal.id', 'merchant_id' => $real['merchant']->id, 'role' => 'merchant_owner']);
        $this->artisan('hontal:create-reviewer')->expectsOutputToContain('already belongs to another Hontal account')->assertFailed();
        $this->assertSame(0, Merchant::where('slug', ReviewTenant::SLUG)->count());

        // A merchant with the slug but without the review marker is never treated as the review tenant
        User::where('email', 'reviewer@hontal.id')->delete();
        $real['merchant']->update(['slug' => ReviewTenant::SLUG]);
        $this->artisan('hontal:create-reviewer')->assertFailed();
        $this->artisan('hontal:reset-reviewer', ['--force' => true])->assertFailed();
        $this->assertSame([1, 1, 0, 1], $this->counts($real['merchant']->id));
    }

    public function test_the_reviewer_signs_in_and_sees_only_the_review_tenant(): void
    {
        $real = $this->realClient();
        $this->artisan('hontal:create-reviewer')->assertSuccessful();
        $merchant = Merchant::where('slug', ReviewTenant::SLUG)->sole();

        $token = $this->postJson('/api/v1/auth/login', ['email' => 'reviewer@hontal.id', 'password' => self::PASSWORD])
            ->assertOk()->json('data.token');
        $this->assertNotEmpty($token);
        $auth = ['Authorization' => "Bearer {$token}"];

        // (the full customer list uses MySQL's GREATEST(); the search goes through the same merchant scope)
        $this->assertStringContainsString('Ibu Siti Rahmawati', $this->getJson('/api/v1/customers/search?q=Siti', $auth)->assertOk()->getContent());
        $this->assertStringNotContainsString('Pelanggan Asli', $this->getJson('/api/v1/customers/search?q=Pelanggan', $auth)->assertOk()->getContent());
        $orders = $this->getJson('/api/v1/orders?per_page=100', $auth)->assertOk()->getContent();
        $this->assertStringContainsString('REV-', $orders);
        $this->assertStringNotContainsString('ORD-REAL-0001', $orders);
        $this->assertStringNotContainsString('Driver Asli', $this->getJson('/api/v1/drivers', $auth)->assertOk()->getContent());
        $this->assertContains($this->getJson("/api/v1/orders/{$real['order']->id}", $auth)->status(), [403, 404]);
        $this->assertContains($this->getJson("/api/v1/customers/{$real['customer']->id}", $auth)->status(), [403, 404]);

        // Every feature, WhatsApp not connected, Embedded Signup without the "only Hontal admins" note
        $this->getJson('/api/v1/features', $auth)->assertOk()->assertJsonPath('data.merchant_platform', true)
            ->assertJsonPath('data.pos', true)->assertJsonPath('data.inventory', true)->assertJsonPath('data.chatbot_replies', true);
        $this->getJson('/api/v1/whatsapp/settings', $auth)->assertOk()->assertJsonPath('data.account', null)
            ->assertJsonPath('data.signup.open_to_merchants', true);
        $this->assertSame((int) $merchant->id, (int) $this->getJson('/api/v1/auth/me', $auth)->assertOk()->json('data.merchant.id'));

        // Admin pages stay closed
        $this->getJson('/api/v1/admin/whatsapp/onboarding', $auth)->assertForbidden();
    }

    public function test_reset_starts_over_and_touches_only_the_review_tenant(): void
    {
        $real = $this->realClient();
        $this->artisan('hontal:create-reviewer')->assertSuccessful();
        $merchant = Merchant::where('slug', ReviewTenant::SLUG)->sole();
        $owner = User::where('email', 'reviewer@hontal.id')->sole();

        // The reviewer connected WhatsApp, chatted, added a customer and a dispatcher
        $account = WaAccount::create(['merchant_id' => $merchant->id, 'connection_type' => 'embedded_signup', 'phone_number_id' => '7777',
                                      'waba_id' => '8888', 'access_token' => 'x', 'status' => 'active']);
        WaTemplate::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'name' => 'hontal_segera_tiba', 'language' => 'id', 'is_active' => true]);
        $chat = WaConversation::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => '6281200001111']);
        WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $chat->id, 'direction' => 'inbound',
                           'type' => 'text', 'wa_id' => '6281200001111', 'body' => 'halo', 'status' => 'received']);
        $onboarding = WaOnboarding::create(['waba_id' => '8888', 'source' => 'embedded_signup', 'status' => 'attached', 'merchant_id' => $merchant->id,
                                            'wa_account_id' => $account->id, 'requested_for_merchant_id' => $merchant->id]);
        Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Added by reviewer', 'phone' => '0800',
                          'default_address' => 'x', 'vip_level' => 'standard', 'is_active' => true]);
        $order = DeliveryOrder::withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('status', 'pending')->sole();
        $order->update(['status' => 'cancelled']);
        User::factory()->create(['merchant_id' => $merchant->id, 'role' => 'dispatcher']);

        $this->artisan('hontal:reset-reviewer', ['--force' => true])->assertSuccessful();

        $this->assertSame([5, 1, 3, 3], $this->counts($merchant->id));
        $this->assertSame(0, Customer::withoutGlobalScopes()->where('customer_name', 'Added by reviewer')->count());
        $this->assertSame(0, WaAccount::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $this->assertSame(0, WaTemplate::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $this->assertSame(0, WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $onboarding->refresh();
        $this->assertSame(['ignored', null, null, null], [$onboarding->status, $onboarding->merchant_id, $onboarding->wa_account_id, $onboarding->requested_for_merchant_id]);
        $this->assertSame(['merchant_owner'], User::where('merchant_id', $merchant->id)->pluck('role')->all());
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
        $this->assertSame('active', MerchantSubscription::where('merchant_id', $merchant->id)->value('status'));

        // The real client keeps everything, including its WhatsApp number
        $this->assertSame([1, 1, 0, 1], $this->counts($real['merchant']->id));
        $this->assertSame('active', $real['account']->fresh()->status);
    }
}
