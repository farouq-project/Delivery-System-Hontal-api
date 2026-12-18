<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\SendAdminAlert;
use App\Models\AdminAlert;
use App\Models\Driver;
use App\Models\PushSubscription;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaMessage;
use App\Services\Alerts\WebPush;
use App\Services\OrderService;
use App\Services\WhatsApp\TrackingKeywords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Fixes after the second live test: held notifications, coexistence, onboarding, alerts, ETA. */
class WhatsAppLiveFixesTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281200001234';
    private const SHOP     = '6281399990000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        $keys = WebPush::generateKeys();
        config(['webpush.public_key' => $keys['public'], 'webpush.private_key' => $keys['private'], 'webpush.subject' => 'https://app.test']);
    }

    private function fakeGraph(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp',
                'contacts' => [['wa_id' => self::CUSTOMER]], 'messages' => [['id' => 'wamid.' . uniqid('', true)]]]),
            'https://fcm.googleapis.com/*' => Http::response('', 201),
        ]);
    }

    private function sent(): array
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('status', 'sent')->orderBy('id')->get()
            ->map(fn ($m) => "{$m->event}:{$m->order_id}")->all();
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
    }

    private function webhook(string $field, array $value): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => $field, 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + $value,
        ]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function ask(string $text): void
    {
        $this->webhook('messages', ['contacts' => [['wa_id' => self::CUSTOMER, 'profile' => ['name' => 'Sari']]],
            'messages' => [['from' => self::CUSTOMER, 'id' => 'wamid.IN' . uniqid(), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    }

    private function appReply(string $text): void
    {
        $this->webhook('smb_message_echoes', ['message_echoes' => [['from' => self::SHOP, 'to' => self::CUSTOMER, 'id' => 'wamid.ECHO' . uniqid(),
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    }

    private function device(User $user, string $endpoint = 'https://fcm.googleapis.com/fcm/send/device-1'): PushSubscription
    {
        $ec = openssl_pkey_get_details(WebPush::newKey())['ec'];
        return PushSubscription::withoutGlobalScopes()->create([
            'merchant_id' => $user->merchant_id, 'user_id' => $user->id, 'endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'p256dh' => WebPush::b64url("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
            'auth' => WebPush::b64url(random_bytes(16)), 'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/131.0 Mobile Safari/537.36',
        ]);
    }

    // ── 1. Nothing held while switched off is sent later ────────────────────────────────

    public function test_orders_changed_while_whatsapp_was_off_are_never_sent_after_switching_on(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->fakeGraph();
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['enabled' => false])->assertOk();

        $order04 = $this->orderFor($merchant, ['order_number' => 'ORD-04']);
        app(OrderService::class)->transition($order04, 'assigned', $owner);
        app(OrderService::class)->transition($order04, 'in_progress', $owner);
        app(OrderService::class)->transition($order04, 'delivered', $owner);

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['enabled' => true])->assertOk();
        $order05 = $this->orderFor($merchant, ['order_number' => 'ORD-05']);
        app(OrderService::class)->transition($order05, 'assigned', $owner);
        $this->work(); // the cron worker runs only now

        $this->assertSame(["assigned:{$order05->id}"], $this->sent());
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->where('order_id', $order04->id)->count());
        Http::assertSentCount(1);
    }

    public function test_a_queued_message_is_skipped_when_whatsapp_is_switched_off_before_it_is_sent(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->fakeGraph();
        $order = $this->orderFor($merchant);
        app(OrderService::class)->transition($order, 'assigned', $owner);
        $this->work(); // builds the message, which waits for its own send job…
        // …in production the send job is queued; switch off in between:
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->sole();
        $message->update(['status' => 'queued', 'wamid' => null, 'sent_at' => null]);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['enabled' => false])->assertOk();
        Http::fake();

        (new \App\Jobs\SendWhatsAppMessage($message->id))->handle(app(\App\Services\WhatsApp\WhatsAppClient::class));

        Http::assertNothingSent();
        $this->assertSame(['skipped', 'Not sent: WhatsApp notifications were switched off.'], [$message->fresh()->status, $message->fresh()->error_message]);
    }

    public function test_notifications_more_than_30_minutes_late_are_skipped_and_logged(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->fakeGraph();
        $order = $this->orderFor($merchant);
        app(OrderService::class)->transition($order, 'assigned', $owner);

        $this->travel(31)->minutes(); // the worker was down
        $this->work();

        Http::assertNothingSent();
        $skipped = WaMessage::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame(['assigned', 'skipped', 'Not sent: more than 30 minutes late.'], [$skipped->event, $skipped->status, $skipped->error_message]);
    }

    public function test_a_queued_message_is_skipped_when_the_order_moved_on(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant, ['status' => 'assigned']);
        $message = WaMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => WaAccount::activeFor($merchant->id)->id, 'order_id' => $order->id,
            'direction' => 'outbound', 'event' => 'assigned', 'type' => 'template', 'payload' => ['to' => self::CUSTOMER], 'status' => 'queued']);
        $order->update(['status' => 'pending']); // unassigned before the queue ran
        Http::fake();

        (new \App\Jobs\SendWhatsAppMessage($message->id))->handle(app(\App\Services\WhatsApp\WhatsAppClient::class));

        Http::assertNothingSent();
        $this->assertSame('Not sent: the order is no longer assigned (now pending).', $message->fresh()->error_message);
    }

    // ── 2. Coexistence: replies sent from the WhatsApp Business app ─────────────────────

    public function test_no_auto_reply_while_the_admin_is_replying_from_the_whatsapp_app(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true]);
        $order = $this->orderFor($merchant, ['status' => 'assigned']);
        $this->fakeGraph();

        $this->appReply('Halo kak, pesanan sedang diantar ya');
        $this->ask('sampai mana kak?');
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->count());

        $this->travel(11)->minutes();
        $this->ask('kak sampai mana ya?');
        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->count());

        // The app reply shows in that order's WhatsApp log
        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'app_reply')->where('order_id', $order->id)->count());
    }

    public function test_the_waiting_list_shows_the_last_reply_from_the_app(): void
    {
        [, $owner] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true]);
        $this->fakeGraph();
        $this->appReply('Sebentar ya kak, saya cek dulu');
        $this->travel(11)->minutes();
        $this->ask('sampai mana kak?'); // no order on the way: waiting

        $this->actingAs($owner)->getJson('/api/v1/whatsapp/attention')
            ->assertJsonPath('data.0.last_app_reply.body', 'Sebentar ya kak, saya cek dulu');
    }

    // ── 2 + 3. "Save and check": coexistence and the webhook subscription ───────────────

    public function test_save_and_check_records_coexistence_and_subscribes_the_app_when_missing(): void
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp();
        $subscribed = false;
        Http::fake(function (Request $request) use (&$subscribed) {
            $url = $request->url();
            if (str_contains($url, '/subscribed_apps')) {
                if ($request->method() === 'POST') {
                    $subscribed = true;
                    return Http::response(['success' => true]);
                }
                return Http::response(['data' => $subscribed ? [['whatsapp_business_api_data' => ['name' => 'Hontal', 'id' => '77']]] : []]);
            }
            if (str_contains($url, 'is_on_biz_app')) {
                return Http::response(['is_on_biz_app' => true, 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED', 'id' => '1111']);
            }
            return Http::response(['display_phone_number' => '+62 813-9999-0000', 'verified_name' => 'Toko', 'id' => '1111']);
        });

        $this->actingAs($owner)->postJson('/api/v1/whatsapp/account/refresh')->assertOk()
            ->assertJsonPath('data.account.is_on_biz_app', true)
            ->assertJsonPath('data.account.platform_type', 'CLOUD_API')
            ->assertJsonPath('data.account.webhook_subscribed', true)
            ->assertJsonPath('data.account.subscribed_apps.0', 'Hontal');
        $this->assertTrue($subscribed);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/9999/subscribed_apps'));
    }

    public function test_an_already_subscribed_account_is_not_subscribed_again(): void
    {
        [, $owner] = $this->merchantWithWhatsApp();
        Http::fake(fn (Request $r) => str_contains($r->url(), '/subscribed_apps')
            ? Http::response(['data' => [['whatsapp_business_api_data' => ['name' => 'Hontal', 'id' => '77']]]])
            : Http::response(['display_phone_number' => '+62 813-9999-0000', 'id' => '1111']));

        $this->actingAs($owner)->postJson('/api/v1/whatsapp/account/refresh')->assertOk()->assertJsonPath('data.account.webhook_subscribed', true);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    // ── 5. Typo-tolerant keywords ───────────────────────────────────────────────────────

    public function test_tracking_questions_match_despite_chat_spellings_and_typos(): void
    {
        $keywords = \App\Models\TenantWaSetting::DEFAULT_KEYWORDS;
        foreach ([
            'kak udh smpai mana ya?', 'paketnya sampe mana kak', 'kurirnya dmn ya', 'kurir nya di mana kak', 'kpn nyampe kak?',
            'estimasinya jam brp?', 'jam brp smpe kak', 'Kurirny dimn??', 'smpe mn kak', 'pesanan saya sampai di mana ya',
            'smapai mana kak', 'SUDAH SAMPAI MANA KAK???', 'kapan ya sampai', 'posis kurir dmn',
        ] as $message) {
            $this->assertTrue(TrackingKeywords::matches($message, $keywords), "should match: {$message}");
        }
        foreach (['terima kasih', 'Terima kasih kak', 'malam', 'Selamat malam kak', 'halo', 'Halo kak, mau pesan galon 2',
                  'ok kak makasih banyak', 'sampai jumpa', 'sudah diterima kak'] as $message) {
            $this->assertFalse(TrackingKeywords::matches($message, $keywords), "should not match: {$message}");
        }
        $this->assertTrue(TrackingKeywords::matches('udh sampe blm kak', ['sudah sampai belum']));
    }

    // ── 6. Tracking page ETA = the notification's estimate ──────────────────────────────

    private function onTheWay(array $driverFix): array
    {
        [$merchant] = $this->merchantWithWhatsApp(['eta_fallback_minutes' => 45, 'avg_speed_kmh' => 20, 'stop_minutes' => 3]);
        $driver = $this->driverFor($merchant, $driverFix);
        $order = $this->orderFor($merchant, ['status' => 'assigned', 'driver_id' => $driver->id, 'assigned_at' => now()->subMinutes(10),
            'delivery_latitude' => -6.82, 'delivery_longitude' => 107.60]);
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'route_date' => today()]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);
        RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'order_id' => $order->id, 'stop_sequence' => 1]);
        return [$merchant, $driver, $order];
    }

    public function test_the_tracking_page_uses_the_live_gps_estimate(): void
    {
        [, , $order] = $this->onTheWay(['current_lat' => -6.90, 'current_lng' => 107.60, 'last_seen' => now()]);

        $data = $this->getJson('/api/v1/track/' . $order->tracking_token)->assertOk()->json('data');

        $this->assertSame('live_gps', $data['prediction_source']);
        $this->assertTrue($data['driver_location_live']);
        $this->assertEqualsWithDelta(35, now()->diffInMinutes(\Carbon\Carbon::parse($data['predicted_delivery_time'])), 1); // 34.7 → 35
    }

    public function test_with_stale_gps_the_tracking_page_shows_the_fallback_and_the_last_location_time(): void
    {
        $lastSeen = now()->subHours(6)->startOfMinute();
        [, , $order] = $this->onTheWay(['current_lat' => -6.84, 'current_lng' => 107.40, 'last_seen' => $lastSeen]);

        $data = $this->getJson('/api/v1/track/' . $order->tracking_token)->assertOk()->json('data');

        $this->assertSame('fallback', $data['prediction_source']);
        $this->assertNull($data['predicted_delivery_time']);
        $this->assertSame(35, $data['eta_minutes']); // 45-minute fallback, assigned 10 minutes ago
        $this->assertFalse($data['driver_location_live']);
        $this->assertSame($lastSeen->format('H:i'), \Carbon\Carbon::parse($data['driver_location_at'])->setTimezone(config('app.timezone'))->format('H:i'));
    }

    // ── 7. Stale-GPS warning data ───────────────────────────────────────────────────────

    public function test_the_orders_list_includes_the_drivers_last_gps_time(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $driver = $this->driverFor($merchant, ['last_seen' => now()->subHour()]);
        $this->orderFor($merchant, ['status' => 'assigned', 'driver_id' => $driver->id]);

        $this->actingAs($owner)->getJson('/api/v1/orders')->assertOk()->assertJsonStructure(['data' => [['driver' => ['id', 'driver_name', 'last_seen']]]]);
    }

    // ── 10. Admin alerts on several channels ────────────────────────────────────────────

    public function test_a_question_alerts_every_admin_in_app_and_by_push_even_without_a_second_number(): void
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true, 'admin_wa_number' => '0813-9999-0000']);
        $account->update(['display_phone_number' => '+62 813-9999-0000']); // only one phone: the shop's own number
        $this->questionTemplate($merchant);
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->device($owner);
        $this->fakeGraph();

        $this->ask('Sudah sampai mana kak?');

        $alerts = AdminAlert::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['in_app:sent', 'in_app:sent', 'push:sent', 'whatsapp:skipped'],
            $alerts->map(fn ($a) => "{$a->channel}:{$a->status}")->all());
        $this->assertSame('Pertanyaan pelanggan perlu dibalas', $alerts->first()->title);
        $this->assertStringContainsString('Sari (0812-0000-1234): “Sudah sampai mana kak?”', $alerts->first()->body);
        $this->assertStringEndsWith('/settings?tab=whatsapp', $alerts->first()->url);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://fcm.googleapis.com/')
            && $r->hasHeader('Content-Encoding', 'aes128gcm') && str_starts_with($r->header('Authorization')[0], 'vapid t='));

        // The bell: each admin sees it unread, then reads it
        $this->actingAs($dispatcher)->getJson('/api/v1/alerts')->assertJsonPath('unread', 1)->assertJsonPath('data.0.kind', 'question');
        $this->actingAs($dispatcher)->postJson('/api/v1/alerts/read')->assertNoContent();
        $this->actingAs($dispatcher)->getJson('/api/v1/alerts')->assertJsonPath('unread', 0);
        $this->actingAs($owner)->getJson('/api/v1/alerts')->assertJsonPath('unread', 1);
    }

    public function test_a_failed_delivery_alerts_the_admins_with_the_order_and_reason(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['notify_assigned' => false]);
        $order = $this->orderFor($merchant, ['status' => 'in_progress', 'order_number' => 'ORD-77']);
        $this->fakeGraph();

        app(OrderService::class)->transition($order, 'failed', $owner, ['reason' => 'Rumah kosong']);

        $alert = AdminAlert::withoutGlobalScopes()->where('channel', 'in_app')->sole();
        $this->assertSame(['failed_delivery', 'Pengiriman gagal: ORD-77', $order->id], [$alert->kind, $alert->title, $alert->order_id]);
        $this->assertStringContainsString('Rumah kosong', $alert->body);
        $this->assertStringEndsWith('/orders?search=ORD-77', $alert->url);
    }

    public function test_email_alerts_go_to_the_chosen_addresses_when_mail_is_set_up(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true]);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['alert_email' => true])->assertStatus(422); // no address yet
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['alert_email' => true, 'alert_push' => false, 'alert_emails' => ['Owner@Toko.test']])->assertOk();
        config(['mail.default' => 'smtp']);
        Mail::fake();
        $this->fakeGraph();

        $this->ask('sampai mana kak?');

        $email = AdminAlert::withoutGlobalScopes()->where('channel', 'email')->sole();
        $this->assertSame(['owner@toko.test', 'sent'], [$email->recipient, $email->status]);
    }

    public function test_alerts_are_logged_as_skipped_when_a_channel_is_not_set_up(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['auto_reply_enabled' => true, 'alert_email' => true, 'alert_emails' => ['a@toko.test']]);
        $this->device($owner);
        config(['webpush.public_key' => null, 'mail.default' => 'log']);
        $this->fakeGraph();

        $this->ask('sampai mana kak?');

        $this->assertSame(['email' => 'skipped', 'push' => 'skipped'],
            AdminAlert::withoutGlobalScopes()->whereIn('channel', ['push', 'email'])->orderBy('channel')->pluck('status', 'channel')->all());
    }

    public function test_devices_subscribe_test_and_are_removed_when_gone(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $ec = openssl_pkey_get_details(WebPush::newKey())['ec'];
        $keys = ['p256dh' => WebPush::b64url("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => WebPush::b64url(random_bytes(16))];
        $endpoint = 'https://fcm.googleapis.com/fcm/send/xyz';

        $this->actingAs($owner)->getJson('/api/v1/push/key')->assertJsonPath('data.public_key', config('webpush.public_key'))->assertJsonPath('data.configured', true);
        $this->actingAs($owner)->postJson('/api/v1/push/subscriptions', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'short', 'auth' => 'x']])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/push/subscriptions', ['endpoint' => $endpoint, 'keys' => $keys])->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/push/subscriptions', ['endpoint' => $endpoint, 'keys' => $keys])->assertCreated(); // same device: one row
        $this->assertSame(1, PushSubscription::withoutGlobalScopes()->count());

        Http::fake(['https://fcm.googleapis.com/*' => Http::sequence()->push('', 201)->push('gone', 410)]);
        $this->actingAs($owner)->postJson('/api/v1/push/test')->assertOk()->assertJsonPath('data.0.ok', true);
        $this->actingAs($owner)->postJson('/api/v1/push/test')->assertOk()->assertJsonPath('data.0.ok', false);
        $this->assertSame(0, PushSubscription::withoutGlobalScopes()->count()); // expired subscription removed
    }

    public function test_web_push_messages_decrypt_with_the_subscription_key(): void
    {
        $browser = WebPush::newKey();
        $ec = openssl_pkey_get_details($browser)['ec'];
        $browserPublic = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $auth = random_bytes(16);

        $body = (new WebPush())->encrypt('{"title":"Tes"}', $browserPublic, $auth);

        // RFC 8188 header: salt(16) | record size(4) | key id length(1) | sender key(65) | ciphertext+tag
        $salt = substr($body, 0, 16);
        $senderPublic = substr($body, 21, 65);
        $shared = openssl_pkey_derive(WebPush::publicKeyFromPoint($senderPublic), $browser);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $browserPublic . $senderPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $record = substr($body, 86);
        $plain = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($record, -16));

        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame('{"title":"Tes"}' . "\x02", $plain);
    }

    public function test_the_vapid_token_is_a_valid_es256_jwt_for_the_push_service(): void
    {
        [$header, $claims, $signature] = explode('.', (new WebPush())->vapidToken('https://fcm.googleapis.com/fcm/send/abc'));
        $raw = WebPush::b64urlDecode($signature);
        $int = fn (string $v) => "\x02" . chr(strlen($v = ltrim($v, "\0") ?: "\0") + (ord($v[0]) > 0x7f ? 1 : 0)) . (ord($v[0]) > 0x7f ? "\0" : '') . $v;
        $der = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        $der = "\x30" . chr(strlen($der)) . $der;

        $this->assertSame(1, openssl_verify("{$header}.{$claims}", $der, WebPush::publicKeyFromPoint(WebPush::b64urlDecode(config('webpush.public_key'))), OPENSSL_ALGO_SHA256));
        $this->assertSame('https://fcm.googleapis.com', json_decode(WebPush::b64urlDecode($claims), true)['aud']);
    }

    public function test_the_overview_reports_the_alert_channels(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $this->device($owner);

        $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertOk()
            ->assertJsonPath('data.settings.alert_push', true)->assertJsonPath('data.settings.alert_in_app', true)
            ->assertJsonPath('data.settings.alert_email', false)->assertJsonPath('data.alert_channels.push_devices', 1)
            ->assertJsonPath('data.alert_channels.push_configured', true);
    }
}
