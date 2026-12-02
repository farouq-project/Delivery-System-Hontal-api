<?php

namespace Tests\Feature\WhatsApp;

use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppTenantIsolationTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private array $a;
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        $this->a = $this->merchantWithWhatsApp([], '11111', 'secret-a');
        $this->b = $this->merchantWithWhatsApp([], '22222', 'secret-b');
        foreach ([$this->a, $this->b] as [$merchant, , $account]) {
            $conversation = WaConversation::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => '62812' . $merchant->id]);
            WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $conversation->id,
                'order_id' => $this->orderFor($merchant)->id, 'direction' => 'outbound', 'event' => 'assigned', 'status' => 'sent']);
        }
    }

    public function test_every_whatsapp_model_only_shows_the_users_own_merchant(): void
    {
        [$merchantA, $ownerA] = $this->a;
        $this->actingAs($ownerA);

        foreach ([TenantWaSetting::class, WaAccount::class, WaTemplate::class, WaConversation::class, WaMessage::class] as $model) {
            $merchants = $model::query()->pluck('merchant_id')->unique()->values()->all();
            $this->assertSame([$merchantA->id], $merchants, $model . ' leaks another merchant');
        }
    }

    public function test_the_settings_api_only_shows_and_changes_the_own_merchant(): void
    {
        [, $ownerA, $accountA] = $this->a;
        [, , $accountB] = $this->b;
        $templateB = WaTemplate::withoutGlobalScopes()->where('merchant_id', $this->b[0]->id)->first();

        $this->actingAs($ownerA)->getJson('/api/v1/whatsapp/settings')
            ->assertOk()
            ->assertJsonPath('data.account.phone_number_id', '11111')
            ->assertJsonMissingPath('data.account.access_token')
            ->assertJsonMissingPath('data.account.app_secret');

        $names = collect($this->actingAs($ownerA)->getJson('/api/v1/whatsapp/templates')->assertOk()->json('data'))->pluck('merchant_id')->unique()->all();
        $this->assertSame([$this->a[0]->id], $names);

        $this->actingAs($ownerA)->putJson("/api/v1/whatsapp/templates/{$templateB->id}", ['name' => 'x', 'language' => 'id'])->assertNotFound();
        $this->actingAs($ownerA)->deleteJson("/api/v1/whatsapp/templates/{$templateB->id}")->assertNotFound();
        $this->assertNotNull($templateB->fresh());

        // B's number cannot be taken over
        $this->actingAs($ownerA)->postJson('/api/v1/whatsapp/account', ['phone_number_id' => '22222', 'access_token' => 't'])->assertStatus(422);
        $this->assertSame($this->b[0]->id, WaAccount::withoutGlobalScopes()->find($accountB->id)->merchant_id);
        $this->assertSame('11111', WaAccount::withoutGlobalScopes()->find($accountA->id)->phone_number_id);
    }

    public function test_an_order_message_log_is_only_visible_to_its_merchant(): void
    {
        [, $ownerA] = $this->a;
        $orderB = WaMessage::withoutGlobalScopes()->where('merchant_id', $this->b[0]->id)->first()->order_id;
        $orderA = WaMessage::withoutGlobalScopes()->where('merchant_id', $this->a[0]->id)->first()->order_id;

        $this->actingAs($ownerA)->getJson("/api/v1/orders/{$orderA}/whatsapp-messages")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($ownerA)->getJson("/api/v1/orders/{$orderB}/whatsapp-messages")->assertNotFound();
    }

    public function test_only_owners_can_open_whatsapp_settings(): void
    {
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->a[0]->id]);

        $this->actingAs($dispatcher)->getJson('/api/v1/whatsapp/settings')->assertForbidden();
    }

    public function test_connecting_checks_the_number_with_meta_and_never_returns_secrets(): void
    {
        [, $ownerA] = $this->a;
        WaAccount::withoutGlobalScopes()->where('merchant_id', $this->a[0]->id)->delete();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['display_phone_number' => '+62 812-0000-0000', 'verified_name' => 'Toko A', 'id' => '106540352242922'])]);

        $response = $this->actingAs($ownerA)->postJson('/api/v1/whatsapp/account', [
            'phone_number_id' => '106540352242922', 'waba_id' => '102290129340398', 'access_token' => 'EAAG-secret-token', 'app_secret' => 'app-secret-value',
        ])->assertOk()->assertJsonPath('data.account.status', 'active')->assertJsonPath('data.account.verified_name', 'Toko A');

        $this->assertStringNotContainsString('EAAG-secret-token', $response->getContent());
        $this->assertStringNotContainsString('app-secret-value', $response->getContent());
        $stored = WaAccount::withoutGlobalScopes()->where('phone_number_id', '106540352242922')->sole();
        $this->assertSame('EAAG-secret-token', $stored->access_token);                 // decrypted by the cast
        $this->assertStringNotContainsString('EAAG', $stored->getRawOriginal('access_token')); // encrypted at rest
    }

    public function test_settings_can_be_saved_and_validated(): void
    {
        [$merchantA, $ownerA] = $this->a;

        $this->actingAs($ownerA)->putJson('/api/v1/whatsapp/settings', ['enabled' => false, 'eta_minutes' => 8, 'avg_speed_kmh' => 30])
            ->assertOk()->assertJsonPath('data.settings.eta_minutes', 8);
        $this->actingAs($ownerA)->putJson('/api/v1/whatsapp/settings', ['eta_minutes' => 0])->assertStatus(422);

        $this->assertFalse(TenantWaSetting::forMerchant($merchantA->id)->enabled);
        $this->assertTrue(TenantWaSetting::forMerchant($this->b[0]->id)->enabled); // B untouched
    }
}
