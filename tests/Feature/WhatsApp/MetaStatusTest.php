<?php

namespace Tests\Feature\WhatsApp;

use App\Models\AdminAlert;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaMetaEvent;
use App\Models\WaOnboarding;
use App\Services\WhatsApp\MetaPlatform;
use App\Services\WhatsApp\MetaStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Meta's notices and status checks become events, summaries and in-app alerts; nothing changes sending */
class MetaStatusTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const WABA = '5550001';
    private const PNID = '7770001';
    private const SECRET = 'platform-secret';

    /** What the fake Meta answers */
    private array $meta = [
        'status' => 'CONNECTED', 'name_status' => 'APPROVED', 'quality_rating' => 'GREEN', 'review' => 'APPROVED',
        'health' => ['can_send_message' => 'AVAILABLE', 'entities' => []], 'fail' => null,
    ];

    private Merchant $merchant;
    private User $owner;
    private User $admin;
    private WaAccount $account;
    private WaOnboarding $onboarding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        MetaPlatform::save(['app_id' => '1234567', 'config_id' => '7654321', 'app_secret' => self::SECRET]);
        $this->merchant = Merchant::factory()->create(['company_name' => 'Toko Contoh']);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id, 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null, 'is_active' => true]);
        $this->account = WaAccount::create([
            'merchant_id' => $this->merchant->id, 'connection_type' => 'embedded_signup', 'phone_number_id' => self::PNID, 'waba_id' => self::WABA,
            'display_phone_number' => '+62 812-0000-0001', 'access_token' => 'biz-token', 'status' => 'active',
        ]);
        $this->onboarding = WaOnboarding::create([
            'waba_id' => self::WABA, 'source' => 'webhook', 'status' => 'attached', 'merchant_id' => $this->merchant->id,
            'wa_account_id' => $this->account->id, 'phone_number_id' => self::PNID, 'onboarded_at' => now(), 'attached_at' => now(),
        ]);
        Http::fake(function (Request $r) {
            if ($this->meta['fail']) {
                return Http::response(['error' => ['code' => $this->meta['fail'][1], 'message' => 'Meta says no']], $this->meta['fail'][0]);
            }
            $path = preg_replace('#^/v[\d.]+/#', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $fields = (string) ($r->data()['fields'] ?? '');
            return match (true) {
                $path === self::PNID && str_contains($fields, 'health_status') => Http::response(['health_status' => $this->meta['health'], 'id' => self::PNID]),
                $path === self::PNID => Http::response(['status' => $this->meta['status'], 'name_status' => $this->meta['name_status'],
                    'quality_rating' => $this->meta['quality_rating'], 'messaging_limit_tier' => 'TIER_250', 'id' => self::PNID]),
                $path === self::WABA => Http::response(['account_review_status' => $this->meta['review'], 'id' => self::WABA]),
                default => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.X']]]),
            };
        });
    }

    private function notice(string $field, array $value, string $secret = self::SECRET)
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'time' => time(), 'changes' => [['field' => $field, 'value' => $value]]]]]);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret),
        ], $raw);
    }

    private function alerts(User $user): \Illuminate\Support\Collection
    {
        return AdminAlert::withoutGlobalScope(MerchantScope::class)->where('user_id', $user->id)->where('kind', 'whatsapp_meta')->orderBy('id')->get();
    }

    private function events(): \Illuminate\Support\Collection
    {
        return WaMetaEvent::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();
    }

    private function health(array ...$errors): array
    {
        return ['can_send_message' => 'BLOCKED', 'entities' => array_map(fn ($e) => ['entity_type' => $e[0], 'can_send_message' => $e[1],
            'errors' => [['error_code' => $e[2], 'error_description' => "Meta error {$e[2]}", 'possible_solution' => 'Fix it']]], $errors)];
    }

    public function test_a_violation_notice_is_kept_and_alerts_hontal_and_the_merchant_once(): void
    {
        $this->notice('account_update', ['event' => 'ACCOUNT_VIOLATION', 'violation_info' => ['violation_type' => 'SCAM']])->assertOk();
        $this->notice('account_update', ['event' => 'ACCOUNT_VIOLATION', 'violation_info' => ['violation_type' => 'SCAM']])->assertOk(); // sent twice

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame(['critical', 'Meta reported a policy violation', (int) $this->merchant->id], [$events[0]->level, $events[0]->title, (int) $events[0]->merchant_id]);
        $this->assertStringContainsString('SCAM', $events[0]->detail);
        $this->assertSame('SCAM', $events[0]->payload['violation_info']['violation_type']);

        $this->assertSame(['/admin/whatsapp'], $this->alerts($this->admin)->pluck('url')->all());
        $this->assertStringContainsString('Toko Contoh', $this->alerts($this->admin)[0]->title);
        $this->assertSame(['/settings?tab=whatsapp'], $this->alerts($this->owner)->pluck('url')->all());

        $this->account->refresh();
        $this->assertSame('active', $this->account->status); // sending is not touched
        $this->assertNotNull($this->account->meta_checked_at); // Meta was asked what changed
        $this->assertSame('ACCOUNT_VIOLATION', $this->onboarding->fresh()->last_event);
    }

    public function test_offboarded_then_reconnected_restores_the_connection_and_tells_everyone(): void
    {
        $this->notice('account_update', ['event' => 'ACCOUNT_OFFBOARDED'])->assertOk();
        $this->account->refresh();
        $this->assertSame('error', $this->account->status);
        $this->assertStringStartsWith(MetaStatus::OFFBOARDED_ERROR, $this->account->last_error);
        $this->assertSame('removed', $this->onboarding->fresh()->status);

        $this->notice('account_update', ['event' => 'ACCOUNT_RECONNECTED'])->assertOk();
        $this->account->refresh();
        $this->assertSame(['active', null], [$this->account->status, $this->account->last_error]);
        $this->assertSame('attached', $this->onboarding->fresh()->status);

        $events = $this->events();
        $this->assertSame([['critical', 'ACCOUNT_OFFBOARDED'], ['ok', 'ACCOUNT_RECONNECTED']], $events->map(fn ($e) => [$e->level, $e->event])->all());
        $this->assertNotNull($events[0]->resolved_at);
        $this->assertCount(2, $this->alerts($this->admin)); // the block and the recovery
        $this->assertStringContainsString('Meta reconnected the account', $this->alerts($this->owner)[1]->title);
    }

    public function test_a_check_summarises_what_meta_reports_and_alerts_on_blocks_and_recoveries(): void
    {
        $status = app(MetaStatus::class);
        $this->meta = ['status' => 'BANNED', 'name_status' => 'DECLINED', 'quality_rating' => 'UNKNOWN', 'review' => 'REJECTED', 'fail' => null,
            'health' => $this->health(['WABA', 'BLOCKED', 141006], ['BUSINESS', 'LIMITED', 141010], ['PHONE_NUMBER', 'LIMITED', 138024])];
        $this->assertSame('critical', $status->check($this->account->fresh())['level']);

        $summary = MetaStatus::summary($this->account->fresh());
        $this->assertSame(['number_banned', 'name_declined', 'review_rejected', 'payment', 'business_unverified'], array_column($summary['problems'], 'key')); // calling over SIP is left out
        $this->assertSame('BANNED', $summary['number_status']);
        $this->assertSame([['critical', 'CHECK_BLOCKED', 'WhatsApp banned this number']], $this->events()->map(fn ($e) => [$e->level, $e->event, $e->title])->all());
        $this->assertCount(1, $this->alerts($this->admin));

        // Reinstated: the number works, only the payment method and the review are still open
        $this->meta = ['status' => 'CONNECTED', 'name_status' => 'AVAILABLE_WITHOUT_REVIEW', 'quality_rating' => 'GREEN', 'review' => 'PENDING', 'fail' => null,
            'health' => $this->health(['WABA', 'BLOCKED', 141006], ['BUSINESS', 'LIMITED', 141010])];
        $this->assertSame('warning', $status->check($this->account->fresh())['level']);
        $this->assertSame(['ok', 'CHECK_CLEARED'], [$this->events()[1]->level, $this->events()[1]->event]);
        $this->assertNotNull($this->events()[0]->resolved_at);
        $this->assertCount(2, $this->alerts($this->owner));

        // The merchant sees what to act on, Hontal sees everything
        $this->assertSame(['payment'], array_column(MetaStatus::summary($this->account->fresh(), forMerchant: true)['problems'], 'key'));
        $this->assertSame(['review_pending', 'payment', 'business_unverified'], array_column(MetaStatus::summary($this->account->fresh())['problems'], 'key'));
    }

    public function test_a_first_check_without_a_block_raises_no_alert(): void
    {
        $this->meta['health'] = $this->health(['WABA', 'BLOCKED', 141006]);
        $this->assertSame('warning', app(MetaStatus::class)->check($this->account)['level']);
        $this->assertCount(0, $this->events());
        $this->assertCount(0, AdminAlert::withoutGlobalScope(MerchantScope::class)->get());
    }

    public function test_check_with_meta_ends_a_stale_disconnect_only_when_meta_says_connected(): void
    {
        $this->account->update(['status' => 'error', 'last_error' => MetaStatus::OFFBOARDED_ERROR . ' (ACCOUNT_OFFBOARDED).']);
        $this->onboarding->update(['status' => 'removed', 'removed_reason' => 'ACCOUNT_OFFBOARDED']);

        $this->meta['status'] = 'BANNED';
        $this->actingAs($this->admin)->postJson("/api/v1/admin/whatsapp/accounts/{$this->account->id}/meta-check")->assertOk()
            ->assertJsonPath('check.repaired', false)->assertJsonPath('data.numbers.0.meta.level', 'critical');
        $this->assertSame('error', $this->account->fresh()->status);

        $this->meta['status'] = 'CONNECTED';
        $this->actingAs($this->admin)->postJson("/api/v1/admin/whatsapp/accounts/{$this->account->id}/meta-check")->assertOk()
            ->assertJsonPath('check.repaired', true)->assertJsonPath('data.numbers.0.status', 'active');
        $this->assertSame('attached', $this->onboarding->fresh()->status);

        // An error that is not the offboarding one stays
        $this->account->refresh()->update(['status' => 'error', 'last_error' => 'Invalid OAuth access token.']);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/whatsapp/accounts/{$this->account->id}/meta-check")->assertOk()->assertJsonPath('check.repaired', false);
        $this->assertSame('error', $this->account->fresh()->status);
    }

    public function test_lost_access_is_critical_but_a_meta_outage_changes_nothing(): void
    {
        $status = app(MetaStatus::class);
        $this->meta['fail'] = [401, 190];
        $this->assertSame('critical', $status->check($this->account)['level']);
        $this->assertSame('access', MetaStatus::summary($this->account->fresh())['problems'][0]['key']);

        $this->account->forceFill(['meta_level' => 'ok'])->save();
        $this->meta['fail'] = [500, 2];
        $result = $status->check($this->account->fresh());
        $this->assertFalse($result['ok']);
        $this->assertSame('ok', $this->account->fresh()->meta_level);
    }

    public function test_optional_notices_and_their_signature(): void
    {
        $this->notice('phone_number_name_update', ['display_phone_number' => '6281200000001', 'decision' => 'REJECTED',
            'requested_verified_name' => 'Toko Contoh', 'rejection_reason' => 'NAME_FORMAT_UNACCEPTABLE'])->assertOk();
        $this->notice('phone_number_quality_update', ['display_phone_number' => '6281200000001', 'event' => 'FLAGGED', 'current_limit' => 'TIER_250'])->assertOk();
        $this->notice('account_review_update', ['decision' => 'REJECTED'])->assertOk();
        $this->notice('account_review_update', ['decision' => 'APPROVED'], 'wrong-secret')->assertStatus(401);

        $this->assertSame([
            ['phone_number_name_update', 'warning', 'Display name not approved: Toko Contoh'],
            ['phone_number_quality_update', 'warning', 'Quality flagged: many customers blocked or reported the number'],
            ['account_review_update', 'critical', 'Meta rejected the account review'],
        ], $this->events()->map(fn ($e) => [$e->source, $e->level, $e->title])->all());
        $this->assertStringContainsString('Name format unacceptable', $this->events()[0]->detail);
        $this->assertCount(1, $this->alerts($this->admin)); // warnings show on the page; only blocks ring the bell
    }

    public function test_owner_sees_own_status_and_access_is_limited(): void
    {
        $this->meta['health'] = $this->health(['WABA', 'BLOCKED', 141006], ['BUSINESS', 'LIMITED', 141010]);
        $this->actingAs($this->owner)->postJson('/api/v1/whatsapp/account/meta-check')->assertOk()
            ->assertJsonPath('data.account.meta.level', 'warning')
            ->assertJsonPath('data.account.meta.problems.0.key', 'payment')
            ->assertJsonCount(1, 'data.account.meta.problems');

        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($dispatcher)->postJson('/api/v1/whatsapp/account/meta-check')->assertForbidden();
        $this->actingAs($this->owner)->postJson("/api/v1/admin/whatsapp/accounts/{$this->account->id}/meta-check")->assertForbidden();

        // Another merchant sees nothing of this one
        $other = Merchant::factory()->create();
        $otherOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $other->id]);
        WaMetaEvent::create(['merchant_id' => $this->merchant->id, 'waba_id' => self::WABA, 'source' => 'check', 'event' => 'X', 'level' => 'critical', 'title' => 'x']);
        $this->actingAs($otherOwner)->getJson('/api/v1/whatsapp/settings')->assertOk()->assertJsonPath('data.account', null);
        $this->assertSame(0, WaMetaEvent::count()); // the merchant scope as that owner
    }

    public function test_admin_page_lists_every_number_and_recent_notices(): void
    {
        config(['whatsapp.meta_auto_check' => true]); // off for the rest of the suite (jobs run inline in tests)
        $manual = WaAccount::create(['merchant_id' => Merchant::factory()->create()->id, 'connection_type' => 'manual', 'phone_number_id' => '8880001',
            'waba_id' => '6660001', 'access_token' => 'own', 'app_secret' => 'own-secret', 'status' => 'active']);
        $this->notice('account_update', ['event' => 'ACCOUNT_VIOLATION'])->assertOk();

        $res = $this->actingAs($this->admin)->getJson('/api/v1/admin/whatsapp/onboarding')->assertOk();
        $this->assertSame([$this->account->id, $manual->id], array_column($res->json('data.numbers'), 'id'));
        $this->assertSame('Toko Contoh', $res->json('data.meta_events.0.merchant'));
        $this->assertSame(MetaStatus::FIELDS, $res->json('data.meta_fields'));
        $this->assertNotNull($manual->fresh()->meta_checked_at); // opening the page refreshed an unchecked number
    }
}
