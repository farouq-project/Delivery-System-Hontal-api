<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Merchant;
use App\Models\PlatformSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaHistoryMessage;
use App\Models\WaMessage;
use App\Models\WaOnboarding;
use App\Models\WaTemplate;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Services\WhatsApp\HontalTemplates;
use App\Services\WhatsApp\MetaPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WhatsApp Embedded Signup: detecting shared accounts, attaching them to merchants, tenant
 * isolation, subscribed_apps, coexistence, copying Hontal's templates — and the manual
 * connection staying as it was.
 */
class WhatsAppEmbeddedSignupTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const WABA = '55500011';
    private const PNID = '66600022';
    private const CLIENT_BUSINESS = '77700033';
    private const PLATFORM_SECRET = 'platform-app-secret';

    /** @var array<string, mixed> what the fake Meta returns for the client's number */
    private array $number = ['is_on_biz_app' => true, 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED'];
    private array $granted = [self::WABA];
    private array $templateErrors = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        $this->fakeMeta();
    }

    private function configureMeta(bool $systemUser = false): void
    {
        MetaPlatform::save(array_filter([
            'app_id' => '1234567', 'config_id' => '7654321', 'app_secret' => self::PLATFORM_SECRET,
            'business_id' => $systemUser ? '88800044' : null, 'system_token' => $systemUser ? 'system-token-x' : null,
        ]));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
    }

    private function owner(?Merchant $merchant = null): array
    {
        $merchant ??= Merchant::factory()->create();
        return [$merchant, User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $merchant->id])];
    }

    private function fakeMeta(): void
    {
        Http::fake(function (Request $r) {
            $path = preg_replace('#^/v[\d.]+/#', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $post = $r->method() === 'POST';
            $number = ['id' => self::PNID, 'display_phone_number' => '+62 851-0000-0001', 'verified_name' => 'Toko Contoh', 'quality_rating' => 'GREEN'] + $this->number;
            return match (true) {
                $path === 'oauth/access_token' => Http::response(['access_token' => 'biz-token-from-code', 'token_type' => 'bearer']),
                $path === 'debug_token' => Http::response(['data' => ['granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => $this->granted]]]]),
                $path === self::CLIENT_BUSINESS . '/system_user_access_tokens' => Http::response(['access_token' => 'biz-token-from-system-user']),
                $path === '88800044/client_whatsapp_business_accounts' => Http::response(['data' => [
                    ['id' => self::WABA, 'name' => 'Toko Contoh', 'owner_business_info' => ['id' => self::CLIENT_BUSINESS]],
                    ['id' => '9999', 'name' => 'Manual one'],
                ]]),
                $path === self::WABA => Http::response(['id' => self::WABA, 'name' => 'Toko Contoh', 'owner_business_info' => ['id' => self::CLIENT_BUSINESS]]),
                $path === self::WABA . '/phone_numbers' => Http::response(['data' => [$number]]),
                $path === self::PNID => Http::response($number),
                $path === self::PNID . '/register' => Http::response(['success' => true]),
                $path === self::PNID . '/smb_app_data' => Http::response(['messaging_product' => 'whatsapp', 'request_id' => 'req-' . ($r->data()['sync_type'] ?? '')]),
                str_ends_with($path, '/subscribed_apps') && $post => Http::response(['success' => true]),
                str_ends_with($path, '/subscribed_apps') => Http::response(['data' => [['whatsapp_business_api_data' => ['name' => 'Hontal', 'id' => '1234567']]]]),
                str_ends_with($path, '/message_templates') && $post => isset($this->templateErrors[$r->data()['name'] ?? ''])
                    ? Http::response(['error' => $this->templateErrors[$r->data()['name']]], 400)
                    : Http::response(['id' => 'tpl-' . ($r->data()['name'] ?? ''), 'status' => 'PENDING', 'category' => 'UTILITY']),
                str_ends_with($path, '/message_templates') => Http::response(['data' => collect(HontalTemplates::STANDARD)->map(fn ($t, $name) => [
                    'id' => 'tpl-' . $name, 'name' => $name, 'language' => 'id', 'status' => $name === 'hontal_segera_tiba' ? 'APPROVED' : 'PENDING', 'category' => 'UTILITY',
                    'components' => [['type' => 'BODY', 'text' => $t[0]]],
                ])->values()->all()]),
                $path === 'me' => Http::response(['id' => '1', 'name' => 'Hontal System User']),
                str_contains($r->url(), 'lookaside.example') => Http::response('HISTORY-FILE', 200, ['Content-Type' => 'image/jpeg']),
                str_starts_with($path, 'media-') => Http::response(['url' => "https://lookaside.example/{$path}", 'mime_type' => 'image/jpeg', 'id' => $path]),
                default => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '6281200001234']], 'messages' => [['id' => 'wamid.X']]]),
            };
        });
    }

    private function detected(array $extra = []): WaOnboarding
    {
        return WaOnboarding::create($extra + [
            'waba_id' => self::WABA, 'owner_business_id' => self::CLIENT_BUSINESS, 'source' => 'embedded_signup', 'status' => 'detected',
            'phone_number_id' => self::PNID, 'business_token' => 'biz-token-from-code', 'token_source' => 'code', 'onboarded_at' => now(),
        ]);
    }

    private function signedPost(array $payload, string $secret)
    {
        $raw = json_encode($payload);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret),
        ], $raw);
    }

    private function accountUpdate(string $event, array $extra = []): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '88800044', 'time' => now()->timestamp, 'changes' => [[
            'field' => 'account_update',
            'value' => ['event' => $event, 'waba_info' => ['waba_id' => self::WABA, 'owner_business_id' => self::CLIENT_BUSINESS]] + $extra,
        ]]]]];
    }

    private function attachTo(Merchant $merchant, array $body = [])
    {
        $onboarding = WaOnboarding::where('waba_id', self::WABA)->firstOrFail();
        return $this->actingAs($this->admin())->postJson("/api/v1/admin/whatsapp/onboarding/{$onboarding->id}/attach", ['merchant_id' => $merchant->id] + $body);
    }

    // ── Detection ─────────────────────────────────────────────────────────────────────

    public function test_signup_exchanges_the_code_and_detects_the_account_for_the_owners_merchant(): void
    {
        $this->configureMeta();
        [$merchant, $owner] = $this->owner();

        $res = $this->actingAs($owner)->postJson('/api/v1/whatsapp/embedded-signup', [
            'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', 'code' => 'CODE-123',
            'data' => ['waba_id' => self::WABA, 'phone_number_id' => self::PNID, 'business_id' => self::CLIENT_BUSINESS],
        ])->assertOk()->assertJsonPath('data.display_phone_number', '+62 851-0000-0001')->assertJsonPath('data.is_on_biz_app', true);
        $this->assertStringNotContainsString('biz-token', $res->getContent());

        $o = WaOnboarding::where('waba_id', self::WABA)->firstOrFail();
        $this->assertSame('detected', $o->status);
        $this->assertSame((int) $merchant->id, (int) $o->requested_for_merchant_id);
        $this->assertSame('biz-token-from-code', $o->business_token);
        $this->assertSame('code', $o->token_source);
        $this->assertSame(self::CLIENT_BUSINESS, $o->owner_business_id);
        $this->assertNotSame('biz-token-from-code', DB::table('wa_onboardings')->value('business_token')); // encrypted at rest
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/access_token') && str_contains($r->url(), 'code=CODE-123')
            && str_contains($r->url(), 'client_id=1234567') && str_contains($r->url(), 'client_secret=' . self::PLATFORM_SECRET));

        // The owner's settings show it waiting for Hontal
        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertOk()
            ->assertJsonPath('data.signup.pending.display_phone_number', '+62 851-0000-0001')
            ->assertJsonPath('data.signup.ready', true)->assertJsonPath('data.signup.open_to_merchants', false);
    }

    public function test_signup_rejects_an_account_the_code_did_not_grant_and_needs_the_setup(): void
    {
        [, $owner] = $this->owner();
        $body = ['event' => 'FINISH', 'code' => 'CODE-1', 'data' => ['waba_id' => self::WABA]];
        $this->actingAs($owner)->postJson('/api/v1/whatsapp/embedded-signup', $body)->assertStatus(422); // not set up yet

        $this->configureMeta();
        $this->granted = ['11111111'];
        $this->actingAs($owner)->postJson('/api/v1/whatsapp/embedded-signup', $body)->assertStatus(422);
        $this->assertSame(0, WaOnboarding::count());
    }

    public function test_partner_added_webhook_detects_an_account_once_and_needs_the_platform_signature(): void
    {
        $this->configureMeta();
        $this->signedPost($this->accountUpdate('PARTNER_ADDED'), 'wrong-secret')->assertStatus(401);
        $this->assertSame(0, WaOnboarding::count());

        $this->signedPost($this->accountUpdate('PARTNER_ADDED'), self::PLATFORM_SECRET)->assertOk();
        $this->signedPost($this->accountUpdate('PARTNER_ADDED'), self::PLATFORM_SECRET)->assertOk();
        $o = WaOnboarding::sole();
        $this->assertSame(['webhook', 'detected', self::CLIENT_BUSINESS, 'PARTNER_ADDED'], [$o->source, $o->status, $o->owner_business_id, $o->last_event]);
        $this->assertNull($o->business_token);

        // Without a signup code the business token comes from Hontal's system user
        $this->configureMeta(systemUser: true);
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $o->refresh();
        $this->assertSame(['biz-token-from-system-user', 'system_user'], [$o->business_token, $o->token_source]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), self::CLIENT_BUSINESS . '/system_user_access_tokens')
            && $r['fetch_only'] === 'true' && $r['appsecret_proof'] === hash_hmac('sha256', 'system-token-x', self::PLATFORM_SECRET));
    }

    public function test_account_update_without_an_app_secret_is_acknowledged_and_ignored(): void
    {
        $this->signedPost($this->accountUpdate('PARTNER_ADDED'), 'any-secret')->assertOk();
        $this->assertSame(0, WaOnboarding::count());
    }

    public function test_discover_lists_the_accounts_shared_with_hontal(): void
    {
        $this->configureMeta(systemUser: true);
        [$merchant, , $manual] = $this->merchantWithWhatsApp(); // WABA 9999, connected manually

        $this->actingAs($this->admin())->postJson('/api/v1/admin/whatsapp/onboarding/discover')->assertOk()->assertJsonPath('added', 2);
        $this->assertSame('detected', WaOnboarding::where('waba_id', self::WABA)->value('status'));
        $known = WaOnboarding::where('waba_id', '9999')->firstOrFail();
        $this->assertSame(['attached', (int) $merchant->id, (int) $manual->id], [$known->status, (int) $known->merchant_id, (int) $known->wa_account_id]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '88800044/client_whatsapp_business_accounts') && str_contains($r->url(), 'appsecret_proof='));
    }

    // ── Attach ────────────────────────────────────────────────────────────────────────

    public function test_attaching_a_coexistence_number_subscribes_hontal_and_skips_registration(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();

        $res = $this->attachTo($merchant)->assertOk();
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)->sole();
        $this->assertSame(['embedded_signup', 'active', self::WABA, self::PNID, true, 'CLOUD_API', 'CONNECTED'],
            [$account->connection_type, $account->status, $account->waba_id, $account->phone_number_id, $account->is_on_biz_app, $account->platform_type, $account->number_status]);
        $this->assertNull($account->app_secret);
        $this->assertSame('biz-token-from-code', $account->access_token);
        $this->assertTrue($account->webhook_subscribed);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), self::WABA . '/subscribed_apps')
            && $r->hasHeader('Authorization', 'Bearer biz-token-from-code'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/register'));

        $o = WaOnboarding::sole();
        $this->assertSame(['attached', (int) $merchant->id, (int) $account->id], [$o->status, (int) $o->merchant_id, (int) $o->wa_account_id]);
        $row = collect($res->json('data.onboardings'))->firstWhere('id', $o->id);
        $this->assertTrue(collect($row['checklist'])->firstWhere('key', 'subscribed')['ok']);
        $this->assertTrue($row['sync']['possible']);
        $this->assertStringNotContainsString('biz-token', $res->getContent());

        // Webhooks for the new number are signed with Hontal's app secret and reach this merchant
        $raw = ['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::PNID],
            'messages' => [['from' => '6281200009999', 'id' => 'wamid.IN1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'halo']]],
        ]]]]]];
        $this->signedPost($raw, self::PLATFORM_SECRET)->assertOk();
        $this->assertSame((int) $merchant->id, (int) WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', 'wamid.IN1')->value('merchant_id'));
    }

    public function test_a_cloud_only_number_is_registered_with_a_pin(): void
    {
        $this->configureMeta();
        $this->number = ['is_on_biz_app' => false, 'platform_type' => 'NOT_APPLICABLE', 'status' => 'PENDING'];
        $this->detected();
        [$merchant] = $this->owner();

        $this->attachTo($merchant)->assertStatus(422)->assertJsonFragment(['message' => 'This number still has to be registered for Cloud API: enter a 6-digit two-step verification PIN.']);
        $this->assertSame(0, WaAccount::withoutGlobalScope(MerchantScope::class)->count());

        $this->attachTo($merchant, ['pin' => '123456'])->assertOk();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), self::PNID . '/register') && $r['pin'] === '123456' && $r['messaging_product'] === 'whatsapp');
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame(['active', false], [$account->status, $account->is_on_biz_app]);
        $this->assertFalse(WaOnboarding::sole()->canSync()); // no coexistence sync for a Cloud API only number
    }

    public function test_tenant_isolation(): void
    {
        $this->configureMeta();
        $this->detected(['verified_name' => 'Toko Contoh']);
        [$merchantA, $ownerA] = $this->owner();
        [$merchantB, $ownerB] = $this->owner();
        WaOnboarding::sole()->update(['requested_for_merchant_id' => $merchantA->id]);

        // Merchant owners never reach the admin endpoints
        $this->actingAs($ownerA)->getJson('/api/v1/admin/whatsapp/onboarding')->assertForbidden();
        $this->actingAs($ownerA)->postJson('/api/v1/admin/whatsapp/onboarding/' . WaOnboarding::sole()->id . '/attach', ['merchant_id' => $merchantA->id])->assertForbidden();

        // Only the merchant that asked sees the account waiting
        $this->actingAs($ownerB)->getJson('/api/v1/whatsapp/settings')->assertOk()->assertJsonPath('data.signup.pending', null);
        $this->actingAs($ownerA)->getJson('/api/v1/whatsapp/settings')->assertOk()->assertJsonPath('data.signup.pending.verified_name', 'Toko Contoh');

        // Attached to A, it cannot go to B; nor can a number another merchant uses
        $this->attachTo($merchantA)->assertOk();
        $this->attachTo($merchantB)->assertStatus(422);
        $this->assertSame(0, WaAccount::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantB->id)->count());

        WaOnboarding::sole()->update(['status' => 'detected', 'merchant_id' => null]);
        $this->attachTo($merchantB)->assertStatus(422)->assertJsonFragment(['message' => 'This WhatsApp number is already connected to another business.']);

        // A's owner sees only A's account in the settings
        $this->actingAs($ownerB)->getJson('/api/v1/whatsapp/settings')->assertOk()->assertJsonPath('data.account', null);
    }

    public function test_a_merchant_with_a_number_keeps_it_unless_replaced(): void
    {
        $this->configureMeta();
        [$merchant, , $manual] = $this->merchantWithWhatsApp();
        $this->detected();

        $this->attachTo($merchant)->assertStatus(422);
        $this->assertSame('active', $manual->fresh()->status);

        $this->attachTo($merchant, ['replace' => true])->assertOk();
        $this->assertSame('disconnected', $manual->fresh()->status);
        $this->assertSame(self::PNID, WaAccount::activeFor($merchant->id)->phone_number_id);
    }

    public function test_partner_removed_ends_the_attached_connection(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();

        $this->signedPost($this->accountUpdate('PARTNER_REMOVED', ['disconnection_info' => ['reason' => 'PRIMARY_INACTIVITY', 'initiated_by' => 'SYSTEM']]), self::PLATFORM_SECRET)->assertOk();
        $o = WaOnboarding::sole();
        $this->assertSame(['removed', 'PRIMARY_INACTIVITY'], [$o->status, $o->removed_reason]);
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->findOrFail($o->wa_account_id);
        $this->assertSame('error', $account->status);
        $this->assertStringContainsString('PRIMARY_INACTIVITY', $account->last_error);

        // Shared again: detected for an admin to attach again
        $this->signedPost($this->accountUpdate('PARTNER_ADDED'), self::PLATFORM_SECRET)->assertOk();
        $this->assertSame('detected', $o->fresh()->status);
    }

    public function test_meta_reconnecting_an_offboarded_account_attaches_it_again(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        // ACCOUNT_OFFBOARDED / ACCOUNT_RECONNECTED name the account in the entry, without waba_info
        $notice = fn (string $event) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'time' => now()->timestamp,
            'changes' => [['field' => 'account_update', 'value' => ['event' => $event]]]]]];

        $this->signedPost($notice('ACCOUNT_OFFBOARDED'), self::PLATFORM_SECRET)->assertOk();
        $o = WaOnboarding::sole();
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->findOrFail($o->wa_account_id);
        $this->assertSame(['removed', 'error'], [$o->status, $account->fresh()->status]);
        $this->assertStringStartsWith(EmbeddedSignup::ENDED, $account->fresh()->last_error);

        $sent = Http::recorded()->count();
        $this->signedPost($notice('ACCOUNT_RECONNECTED'), self::PLATFORM_SECRET)->assertOk();
        $this->assertSame(['attached', null, 'ACCOUNT_RECONNECTED'], [$o->fresh()->status, $o->fresh()->removed_reason, $o->fresh()->last_event]);
        $this->assertSame(['active', null], [$account->fresh()->status, $account->fresh()->last_error]);
        $this->assertSame((int) $merchant->id, (int) $o->fresh()->merchant_id);
        $this->assertSame($sent, Http::recorded()->count()); // nothing sent to Meta
    }

    public function test_refresh_reattaches_a_reconnected_account_so_its_sync_can_still_run(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $o = WaOnboarding::sole();
        // Left "removed" by an offboarding notice although Meta reconnected the number (before this fix)
        $o->update(['status' => 'removed', 'removed_reason' => 'ACCOUNT_OFFBOARDED', 'last_event' => 'ACCOUNT_RECONNECTED']);
        $admin = $this->admin();
        $this->actingAs($admin)->getJson('/api/v1/admin/whatsapp/onboarding')->assertOk()
            ->assertJsonPath('data.onboardings.0.status', 'removed')->assertJsonPath('data.onboardings.0.sync.possible', false);

        // Meta does not report the number as connected: stays removed
        $this->number = ['is_on_biz_app' => true, 'platform_type' => 'CLOUD_API', 'status' => 'BANNED'];
        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$o->id}/refresh")->assertOk();
        $this->assertSame('removed', $o->fresh()->status);

        $this->number = ['is_on_biz_app' => true, 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED'];
        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$o->id}/refresh")->assertOk()
            ->assertJsonPath('data.onboardings.0.status', 'attached')->assertJsonPath('data.onboardings.0.sync.possible', true);
        $this->assertSame(0, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/smb_app_data'))->count());

        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$o->id}/sync")->assertOk();
        $this->assertSame(['req-smb_app_state_sync', 'req-history'], [$o->fresh()->contacts_sync_request_id, $o->fresh()->history_sync_request_id]);
    }

    // ── Templates ─────────────────────────────────────────────────────────────────────

    public function test_copy_hontal_templates_submits_the_six_with_samples_and_shows_their_status(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $this->templateErrors = ['hontal_kendala_admin' => ['message' => 'Message template "hontal_kendala_admin" already exists in Indonesian', 'code' => 100, 'error_subcode' => 2388023]];

        $id = WaOnboarding::sole()->id;
        $res = $this->actingAs($this->admin())->postJson("/api/v1/admin/whatsapp/onboarding/{$id}/templates")->assertOk();

        $results = collect($res->json('results'))->keyBy('name');
        $this->assertCount(6, $results);
        $this->assertSame('exists', $results['hontal_kendala_admin']['result']);
        $this->assertSame('submitted', $results['hontal_pesanan_dikirim']['result']);
        $this->assertSame('APPROVED', $results['hontal_segera_tiba']['status']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), self::WABA . '/message_templates')
            && $r['name'] === 'hontal_pesanan_dikirim' && $r['category'] === 'UTILITY' && $r['language'] === 'id'
            && $r['components'][0]['example']['body_text'][0] === ['Sari', 'ORD-20261203-0042', '40']);

        // Stored for the merchant and mapped to their notifications
        $local = WaTemplate::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)->get()->keyBy('name');
        $this->assertCount(6, $local);
        $this->assertSame('assigned', $local['hontal_pesanan_dikirim']->event);
        $this->assertSame(['customer_name', 'order_number', 'eta_minutes'], $local['hontal_pesanan_dikirim']->parameters);
        $row = collect($res->json('data.onboardings'))->firstWhere('id', $id);
        $this->assertSame('APPROVED', collect($row['templates'])->firstWhere('name', 'hontal_segera_tiba')['status']);
    }

    public function test_owner_copies_the_standard_templates_and_submits_an_own_template(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->actingAs($owner)->postJson('/api/v1/whatsapp/templates/copy-standard')->assertOk()->assertJsonCount(6, 'results');

        $own = WaTemplate::create(['merchant_id' => $merchant->id, 'name' => 'promo_pengingat', 'language' => 'id', 'category' => 'utility',
            'body_text' => 'Halo {{1}}, pesanan {{2}} siap.', 'parameters' => ['customer_name', 'order_number'], 'is_active' => true]);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/templates/{$own->id}/submit")->assertOk()->assertJsonPath('data.meta_status', 'PENDING');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && ($r['name'] ?? null) === 'promo_pengingat'
            && $r['components'][0]['example']['body_text'][0] === ['Pelanggan Contoh', 'ORD-CONTOH-0001']);
        $this->assertSame('tpl-promo_pengingat', $own->fresh()->meta_template_id);

        // Another merchant's template is not reachable
        [, $other] = $this->owner();
        $this->actingAs($other)->postJson("/api/v1/whatsapp/templates/{$own->id}/submit")->assertNotFound();
    }

    // ── Coexistence sync ──────────────────────────────────────────────────────────────

    public function test_coexistence_sync_runs_once_within_24_hours(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $id = WaOnboarding::sole()->id;
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$id}/sync")->assertOk();
        $o = WaOnboarding::sole();
        $this->assertSame(['req-smb_app_state_sync', 'req-history'], [$o->contacts_sync_request_id, $o->history_sync_request_id]);
        $this->assertSame(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/smb_app_data'))->count());

        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$id}/sync")->assertStatus(422); // only once
        $this->assertSame(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/smb_app_data'))->count());

        // Too late, or not a WhatsApp Business app number
        $o->update(['contacts_sync_at' => null, 'history_sync_at' => null, 'onboarded_at' => now()->subHours(25)]);
        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$id}/sync")->assertStatus(422);
        $o->update(['onboarded_at' => now(), 'is_on_biz_app' => false]);
        $this->actingAs($admin)->postJson("/api/v1/admin/whatsapp/onboarding/{$id}/sync")->assertStatus(422);
    }

    public function test_history_and_contacts_are_stored_apart_from_live_messages(): void
    {
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $meta = ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '6285100000001', 'phone_number_id' => self::PNID]];
        $wrap = fn (string $field, array $value) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'changes' => [['field' => $field, 'value' => $meta + $value]]]]];
        $oneContact = ['state_sync' => [['type' => 'contact', 'contact' => ['full_name' => 'Early', 'phone_number' => '6281200002222'], 'action' => 'add']]];

        // Nothing is kept before Hontal asked for the sync
        $this->signedPost($wrap('smb_app_state_sync', $oneContact), self::PLATFORM_SECRET)->assertOk();
        $this->assertSame(0, WaContact::withoutGlobalScope(MerchantScope::class)->count());
        $this->actingAs($this->admin())->postJson('/api/v1/admin/whatsapp/onboarding/' . WaOnboarding::sole()->id . '/sync')->assertOk();

        $this->signedPost($wrap('history', ['history' => [['metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 55], 'threads' => [[
            'id' => '6281200001111', 'messages' => [
                ['from' => '6285100000001', 'id' => 'wamid.H1', 'timestamp' => '1739230955', 'type' => 'text', 'text' => ['body' => 'Pesanan sudah dikirim'], 'history_context' => ['status' => 'read']],
                ['from' => '6281200001111', 'id' => 'wamid.H2', 'timestamp' => '1739230970', 'type' => 'text', 'text' => ['body' => 'Terima kasih']],
            ],
        ]]]]]), self::PLATFORM_SECRET)->assertOk();
        $this->signedPost($wrap('history', ['history' => [['metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 55], 'threads' => [[
            'id' => '6281200001111', 'messages' => [['from' => '6281200001111', 'id' => 'wamid.H2', 'timestamp' => '1739230970', 'type' => 'text', 'text' => ['body' => 'Terima kasih']]],
        ]]]]]), self::PLATFORM_SECRET)->assertOk(); // repeated: stored once

        $rows = WaHistoryMessage::withoutGlobalScope(MerchantScope::class)->orderBy('wamid')->get();
        $this->assertSame([['outbound', 'Pesanan sudah dikirim'], ['inbound', 'Terima kasih']], $rows->map(fn ($r) => [$r->direction, $r->body])->all());
        $this->assertSame((int) $merchant->id, (int) $rows[0]->merchant_id);
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->count()); // never seen by the bot or the alerts
        $this->assertSame(0, WaConversation::withoutGlobalScope(MerchantScope::class)->count());
        $this->assertSame(55, WaOnboarding::sole()->history_progress);

        $this->signedPost($wrap('history', ['history' => [['errors' => [['code' => 2593109, 'title' => 'History sharing declined']]]]]), self::PLATFORM_SECRET)->assertOk();
        $this->assertTrue(WaOnboarding::sole()->history_declined);

        $contact = fn (string $action, array $c) => ['type' => 'contact', 'contact' => $c, 'action' => $action, 'metadata' => ['timestamp' => '1738346006']];
        $this->signedPost($wrap('smb_app_state_sync', ['state_sync' => [
            $contact('add', ['full_name' => 'Bu Sari Warung', 'first_name' => 'Sari', 'phone_number' => '6281200001111']),
            $contact('add', ['full_name' => 'No number', 'user_id' => 'ID.123']),
        ]]), self::PLATFORM_SECRET)->assertOk();
        $this->signedPost($wrap('smb_app_state_sync', ['state_sync' => [$contact('remove', ['phone_number' => '6281200001111'])]]), self::PLATFORM_SECRET)->assertOk();
        $c = WaContact::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame(['6281200001111', 'Bu Sari Warung'], [$c->wa_id, $c->full_name]);
        $this->assertNotNull($c->removed_at);
    }

    public function test_history_keeps_the_full_message_and_a_copy_of_its_media(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->configureMeta();
        $this->detected();
        [$merchant] = $this->owner();
        $this->attachTo($merchant)->assertOk();
        $this->actingAs($this->admin())->postJson('/api/v1/admin/whatsapp/onboarding/' . WaOnboarding::sole()->id . '/sync')->assertOk();
        $meta = ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '6285100000001', 'phone_number_id' => self::PNID]];
        $at = (string) now()->subDays(3)->timestamp;
        $this->signedPost(['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'changes' => [['field' => 'history', 'value' => $meta + ['history' => [[
            'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100], 'threads' => [['id' => '6281200001111', 'messages' => [
                ['from' => '6281200001111', 'id' => 'wamid.HL', 'timestamp' => $at, 'type' => 'location', 'location' => ['latitude' => -6.9, 'longitude' => 107.6, 'name' => 'Rumah']],
                ['from' => '6281200001111', 'id' => 'wamid.HI', 'timestamp' => $at, 'type' => 'image', 'image' => ['id' => 'media-h1', 'caption' => 'bukti transfer']],
                ['from' => '6285100000001', 'id' => 'wamid.HD', 'timestamp' => $at, 'type' => 'document', 'document' => ['filename' => 'katalog.pdf']],
            ]]],
        ]]]]]]]], self::PLATFORM_SECRET)->assertOk();

        $rows = WaHistoryMessage::withoutGlobalScope(MerchantScope::class)->get()->keyBy('wamid');
        $this->assertSame('[location]', $rows['wamid.HL']->body); // the short form stays as before
        $this->assertSame(-6.9, $rows['wamid.HL']->payload['location']['latitude']);
        $this->assertSame('stored', $rows['wamid.HI']->media_status);
        $this->assertNull($rows['wamid.HD']->media_status); // no media id: nothing to fetch
        $this->assertStringStartsWith("wa-media/{$merchant->id}/history/", $rows['wamid.HI']->media_path);
        $this->assertSame('HISTORY-FILE', \Illuminate\Support\Facades\Storage::disk('local')->get($rows['wamid.HI']->media_path));

        $export = collect(iterator_to_array(app(\App\Services\ChatData\ChatExporter::class)
            ->rows($merchant->id, now()->subDays(10), now(), ['history'], false), false))->keyBy('text');
        $this->assertTrue($export->has('[lokasi] Rumah (-6.9, 107.6)'));
        $this->assertSame('file:' . $rows['wamid.HI']->media_path, $export['[foto] bukti transfer']['media_ref']);
        $this->assertSame(['history', 'admin_app'], [$export['[dokumen] katalog.pdf']['source'], $export['[dokumen] katalog.pdf']['sender_role']]);
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->count());
    }

    // ── Manual connection and credentials ─────────────────────────────────────────────

    public function test_manual_connection_is_unchanged(): void
    {
        $this->configureMeta(); // a platform secret exists, but a manual account keeps its own
        [$merchant, $owner] = $this->owner();

        $this->actingAs($owner)->postJson('/api/v1/whatsapp/account', [
            'phone_number_id' => self::PNID, 'waba_id' => self::WABA, 'access_token' => 'own-token', 'app_secret' => 'own-secret',
        ])->assertOk()->assertJsonPath('data.account.connection_type', 'manual')->assertJsonPath('data.account.status', 'active')
            ->assertJsonPath('data.account.has_app_secret', true)->assertJsonPath('data.account.is_on_biz_app', true);
        $account = WaAccount::activeFor($merchant->id);
        $this->assertSame(['own-token', 'own-secret'], [$account->access_token, $account->app_secret]);
        // An app is subscribed already, so "Save and check" does not subscribe again
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/subscribed_apps'));

        $raw = ['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::PNID],
            'messages' => [['from' => '6281200009999', 'id' => 'wamid.M1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'halo']]],
        ]]]]]];
        $this->signedPost($raw, self::PLATFORM_SECRET)->assertStatus(401); // the account's own secret applies
        $this->signedPost($raw, 'own-secret')->assertOk();
        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', 'wamid.M1')->count());
    }

    public function test_meta_credentials_are_write_only_and_encrypted(): void
    {
        $admin = $this->admin();
        $res = $this->actingAs($admin)->putJson('/api/v1/admin/whatsapp/onboarding/meta', [
            'app_id' => '1234567', 'config_id' => '7654321', 'business_id' => '88800044', 'app_secret' => 'very-secret-1', 'system_token' => 'EAAsystem-token-2', 'version' => 'v5',
        ])->assertOk()->assertJsonPath('data.meta.has_app_secret', true)->assertJsonPath('data.meta.has_system_token', true)
            ->assertJsonPath('data.meta.version', 'v5')->assertJsonPath('data.meta.signup_ready', true);
        $this->assertStringNotContainsString('very-secret-1', $res->getContent());
        $this->assertStringNotContainsString('EAAsystem-token-2', $res->getContent());
        $this->assertStringNotContainsString('very-secret-1', (string) PlatformSetting::where('key', 'whatsapp.meta_app_secret')->value('value'));

        // Empty secret fields keep what is saved
        $this->actingAs($admin)->putJson('/api/v1/admin/whatsapp/onboarding/meta', ['app_id' => '1234567', 'app_secret' => ''])->assertOk();
        $this->assertSame('very-secret-1', MetaPlatform::appSecret());

        // From a local file through artisan: key names only in the output
        $file = tempnam(sys_get_temp_dir(), 'meta');
        file_put_contents($file, "# Hontal Meta app\nMETA_APP_SECRET=file-secret-3\nMETA_SYSTEM_USER_TOKEN=EAAfile-token-4\nES_VERSION=v4\n");
        $this->artisan('whatsapp:meta-credentials', ['file' => $file])
            ->expectsOutputToContain('Saved: META_APP_SECRET, META_SYSTEM_USER_TOKEN')
            ->doesntExpectOutputToContain('file-secret-3')->assertSuccessful();
        @unlink($file);
        $this->assertSame(['file-secret-3', 'EAAfile-token-4', 'v4'], [MetaPlatform::appSecret(), MetaPlatform::systemToken(), MetaPlatform::version()]);

        [, $owner] = $this->owner();
        $this->actingAs($owner)->putJson('/api/v1/admin/whatsapp/onboarding/meta', ['app_secret' => 'x'])->assertForbidden();
    }
}
