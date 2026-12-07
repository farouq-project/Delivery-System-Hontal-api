<?php

namespace Tests\Feature\WhatsApp;

use App\Models\AdminAlert;
use App\Models\AiUsageLog;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Intake\Ai\OrderExtractor;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Order via WhatsApp chat: the bot collects an order, confirms the location and the summary, then creates it. */
class WhatsAppIntakeTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281200001234';
    private const SHOP     = '6281399990000';
    private const DEPOT    = [-6.9116, 107.6949];

    private FakeOrderExtractor $ai;
    private int $galon;
    private int $gas;
    /** @var array<string, array> typed address => Google result */
    private array $geocodes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        config(['whatsapp.queue_connection' => 'database', 'services.google.maps_api_key' => 'test-key']);
        $this->ai = new FakeOrderExtractor();
        $this->app->instance(OrderExtractor::class, $this->ai);
        Storage::fake('local');
        Http::fake(fn (HttpRequest $r) => $this->fakeHttp($r));
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta')); // a Monday morning
    }

    private function fakeHttp(HttpRequest $r)
    {
        $url = $r->url();
        if (str_contains($url, 'maps.googleapis.com')) {
            if (isset($r['latlng'])) {
                return Http::response(['status' => 'OK', 'results' => [['formatted_address' => 'Jl. Contoh No. 1, Ujungberung, Bandung', 'place_id' => 'p1']]]);
            }
            $hit = $this->geocodes[$r['address']] ?? null;
            return Http::response($hit ? ['status' => 'OK', 'results' => [$hit]] : ['status' => 'ZERO_RESULTS', 'results' => []]);
        }
        if (str_contains($url, 'graph.facebook.com') && $r->method() === 'GET' && str_contains($url, 'media-')) {
            return Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', 'mime_type' => 'image/jpeg']);
        }
        if (str_contains($url, 'lookaside.fbsbx.com')) {
            return Http::response('JPEG-BYTES', 200, ['Content-Type' => 'image/jpeg']);
        }
        if (str_contains($url, 'midtrans.com')) {
            return Http::response(['token' => 'snap-1', 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-1']);
        }
        return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => self::CUSTOMER]], 'messages' => [['id' => 'wamid.' . uniqid('', true)]]]);
    }

    // ── Setup helpers ──

    private function shop(array $settings = [], string $phoneNumberId = '1111', string $secret = 'secret-a'): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp($settings + ['auto_reply_enabled' => false, 'intake_enabled' => true], $phoneNumberId, $secret);
        $account->update(['display_phone_number' => '+62 813-9999-0000']);
        $merchant->update(['company_name' => 'Toko Segar']);
        MerchantSetting::create(['merchant_id' => $merchant->id, 'depot_latitude' => self::DEPOT[0], 'depot_longitude' => self::DEPOT[1], 'max_delivery_radius_km' => 10]);
        $this->galon = $this->product($merchant, 'Aqua Galon 19L', 'galon', 20000);
        $this->gas = $this->product($merchant, 'Gas Elpiji 3 kg', 'tabung', 22000);
        return [$merchant, $owner, $account];
    }

    private function product(Merchant $merchant, string $name, string $unit, float $price): int
    {
        $productId = DB::table('products')->insertGetId(['merchant_id' => $merchant->id, 'name' => $name, 'base_unit' => $unit, 'created_at' => now(), 'updated_at' => now()]);
        return DB::table('product_units')->insertGetId(['merchant_id' => $merchant->id, 'product_id' => $productId, 'unit_label' => $unit,
            'selling_price' => $price, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function webhook(string $field, array $value, string $phoneNumberId = '1111', string $secret = 'secret-a'): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [[
            'field' => $field, 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId]] + $value,
        ]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret),
        ], $raw)->assertOk();
    }

    private function incoming(array $message, string $phoneNumberId = '1111', string $secret = 'secret-a'): void
    {
        $message += ['from' => self::CUSTOMER, 'id' => 'wamid.IN' . uniqid('', true), 'timestamp' => (string) now()->timestamp];
        $this->webhook('messages', ['contacts' => [['wa_id' => self::CUSTOMER, 'profile' => ['name' => 'Sari WA']]], 'messages' => [$message]], $phoneNumberId, $secret);
    }

    private function say(string $text, string $phoneNumberId = '1111', string $secret = 'secret-a'): void
    {
        $this->incoming(['type' => 'text', 'text' => ['body' => $text]], $phoneNumberId, $secret);
    }

    private function shareLocation(float $lat, float $lng): void
    {
        $this->incoming(['type' => 'location', 'location' => ['latitude' => $lat, 'longitude' => $lng]]);
    }

    private function tap(string $id, string $title = 'tombol'): void
    {
        $this->incoming(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]);
    }

    private function photo(): void
    {
        $this->incoming(['type' => 'image', 'image' => ['id' => 'media-77', 'mime_type' => 'image/jpeg']]);
    }

    private function appReply(string $text): void
    {
        $this->webhook('smb_message_echoes', ['message_echoes' => [['from' => self::SHOP, 'to' => self::CUSTOMER, 'id' => 'wamid.E' . uniqid('', true),
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    }

    private function conversation(): WaConversation
    {
        return WaConversation::withoutGlobalScope(MerchantScope::class)->where('wa_id', self::CUSTOMER)->firstOrFail();
    }

    private function startOrder(User $user): void
    {
        $this->actingAs($user)->postJson("/api/v1/whatsapp/chats/{$this->conversation()->id}/start-order")->assertCreated();
    }

    private function intake(): WaIntake
    {
        return WaIntake::withoutGlobalScope(MerchantScope::class)->latest('id')->firstOrFail();
    }

    /** What the bot said, oldest first */
    private function bot(): array
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->orderBy('id')->pluck('body')->all();
    }

    private function lastBot(): string
    {
        return (string) last($this->bot());
    }

    private function lastBotPayload(): array
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->latest('id')->firstOrFail()->payload;
    }

    private function alerts(string $kind): \Illuminate\Support\Collection
    {
        return AdminAlert::withoutGlobalScopes()->where('kind', $kind)->where('channel', 'in_app')->orderBy('id')->get();
    }

    private function items(array ...$items): array
    {
        return ['intent' => 'order', 'items' => array_map(fn ($i) => $i + ['quantity' => null, 'unit' => null, 'action' => 'add', 'catalogue_id' => null], $items)];
    }

    /** New customer, sharelock near the depot, name, then the summary */
    private function toSummary(User $owner): void
    {
        $this->say('halo kak mau pesan');
        $this->ai->will(['intent' => 'order']);
        $this->startOrder($owner);
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'aqua galon', 'quantity' => 2], ['catalogue_id' => $this->gas, 'text' => 'gas 3kg', 'quantity' => 1]));
        $this->say('aqua galon 2 sama gas 3kg 1');
        $this->shareLocation(-6.9150, 107.7000);
        $this->tap('loc:yes', 'Benar');
        $this->ai->will(['intent' => 'order', 'customer_name' => 'Budi']);
        $this->say('atas nama Budi');
    }

    // ── Tests ──

    public function test_it_is_off_by_default_and_changes_nothing_then(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['auto_reply_enabled' => false]);
        $this->say('mau pesan galon 2');

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/chats/{$this->conversation()->id}/start-order")
            ->assertStatus(422)->assertJsonPath('message', 'Order via chat is switched off for this merchant.');
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count());
        $this->assertSame([], $this->ai->calls);
        $this->assertNotNull($this->conversation()->unanswered_since); // the unanswered clock runs as before
    }

    public function test_a_full_cash_on_delivery_order_with_a_shared_location(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->toSummary($owner);

        $bot = $this->bot();
        $this->assertStringContainsString('Saya asisten otomatis Toko Segar', $bot[0]);
        $this->assertStringContainsString('Mau pesan apa saja', $bot[0]);
        $this->assertStringContainsString('kirim lokasi', $bot[1]);
        $this->assertSame('location_request_message', WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->orderBy('id')->skip(1)->first()->payload['interactive']['type']);
        $this->assertStringContainsString('Jl. Contoh No. 1, Ujungberung', $bot[2]); // reverse geocoded
        $this->assertStringContainsString('atas nama siapa', $bot[3]);
        $summary = $bot[4];
        $this->assertStringContainsString('Aqua Galon 19L (galon) × 2 — Rp 40.000', $summary);
        $this->assertStringContainsString('Gas Elpiji 3 kg (tabung) × 1 — Rp 22.000', $summary);
        $this->assertStringContainsString('Total: Rp 62.000', $summary);
        $this->assertStringContainsString('Diantar: Hari ini, Senin, 7 Des 2026', $summary);
        $this->assertStringContainsString('Bayar di tempat (COD)', $summary);
        $this->assertSame(0, Customer::withoutGlobalScope(MerchantScope::class)->count()); // nothing saved before the order

        $this->say('iya kak'); // a plain yes: no AI call
        $intake = $this->intake();
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($intake->order_id);

        $this->assertSame('completed', $intake->status);
        $this->assertSame('pending', $order->status);
        $this->assertSame('merchant_managed', $order->delivery_type);
        $this->assertEquals(62000, $order->order_value);
        $this->assertSame('cash', $order->payment_method);
        $this->assertSame('Budi', $order->customer_name);
        $this->assertSame('081200001234', $order->customer_phone);
        $this->assertSame([['name' => 'Aqua Galon 19L (galon)', 'quantity' => 2], ['name' => 'Gas Elpiji 3 kg (tabung)', 'quantity' => 1]], $order->items);
        $this->assertSame('2026-12-07', $order->requested_delivery_date->format('Y-m-d'));
        $this->assertEqualsWithDelta(-6.9150, $order->delivery_latitude, 0.00001);
        $customer = Customer::withoutGlobalScope(MerchantScope::class)->findOrFail($order->customer_id);
        $this->assertSame(['Budi', 'manual_pin'], [$customer->customer_name, $customer->location_source]);
        $this->assertEqualsWithDelta(107.7000, $customer->default_longitude, 0.00001);
        $this->assertStringContainsString("No. {$order->order_number}", $this->lastBot());
        $this->assertSame($customer->id, $this->conversation()->customer_id);

        // AI usage: 3 calls (the earlier "mau pesan", the products, the name), tracked per intake and per merchant
        $this->assertSame(3, $intake->ai_calls);
        $this->assertSame(3, AiUsageLog::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->count());
        $this->assertEqualsWithDelta(3 * (1000 * 0.25 + 200 * 2) / 1_000_000, $intake->ai_cost_usd, 0.000001);
        // the earlier message was read when the intake started
        $this->assertSame(['halo kak mau pesan'], $this->ai->calls[0]['messages']);
        $this->assertSame('Toko Segar', $this->ai->calls[0]['shop']);
        $this->assertSame([['id' => $this->galon, 'name' => 'Aqua Galon 19L (galon)'], ['id' => $this->gas, 'name' => 'Gas Elpiji 3 kg (tabung)']], $this->ai->calls[0]['catalogue']);

        // An ordinary order: the Stage 1 notification goes out when a driver is assigned
        app(OrderService::class)->transition($order, 'assigned', $owner, ['driver_id' => $this->driverFor($merchant)->id]);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true]);
        $this->assertTrue(WaMessage::withoutGlobalScope(MerchantScope::class)->where('order_id', $order->id)->where('event', 'assigned')->exists());
    }

    public function test_a_typed_address_is_proposed_as_a_pin_only_when_precise(): void
    {
        [, $owner] = $this->shop();
        $this->geocodes['Jl. Melati No. 5 Ujungberung'] = ['formatted_address' => 'Jl. Melati No.5, Ujungberung, Bandung', 'place_id' => 'm5',
            'geometry' => ['location' => ['lat' => -6.913, 'lng' => 107.697], 'location_type' => 'ROOFTOP'], 'types' => ['street_address']];
        $this->geocodes['dekat masjid'] = ['formatted_address' => 'Bandung, Jawa Barat', 'place_id' => 'b',
            'geometry' => ['location' => ['lat' => -6.9, 'lng' => 107.6], 'location_type' => 'APPROXIMATE'], 'types' => ['locality', 'political']];

        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);

        $this->ai->will(['intent' => 'order', 'address_text' => 'dekat masjid']);
        $this->say('dekat masjid');
        $this->assertStringContainsString('belum ketemu titik yang pas', $this->lastBot());
        $this->assertSame('location_request_message', $this->lastBotPayload()['interactive']['type']);
        $this->assertNull($this->intake()->latitude); // a vague match is never kept

        $this->ai->will(['intent' => 'order', 'address_text' => 'Jl. Melati No. 5 Ujungberung']);
        $this->say('Jl. Melati No. 5 Ujungberung');
        $pin = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->where('type', 'location')->firstOrFail();
        $this->assertEquals(['latitude' => -6.913, 'longitude' => 107.697, 'name' => 'Lokasi pengantaran', 'address' => 'Jl. Melati No.5, Ujungberung, Bandung'], $pin->payload['location']);
        $this->assertStringContainsString('Titik di peta di atas sudah sesuai', $this->lastBot());
        $this->assertNull($this->intake()->location_confirmed_at);

        $this->say('bukan'); // wrong pin: asks for a shared location
        $this->assertSame('location_request_message', $this->lastBotPayload()['interactive']['type']);
        $this->assertNull($this->intake()->latitude);

        $this->shareLocation(-6.9140, 107.6960);
        $this->say('ya betul');
        $intake = $this->intake();
        $this->assertNotNull($intake->location_confirmed_at);
        $this->assertSame(['sharelock', 'Jl. Melati No. 5 Ujungberung'], [$intake->location_source, $intake->address]); // the typed address, the shared pin
    }

    public function test_a_location_outside_the_radius_waits_for_the_admin_with_the_distance(): void
    {
        [, $owner] = $this->shop();
        $this->say('pesan galon 1');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->shareLocation(-7.2135, 107.9046); // Garut, about 41 km away
        $this->tap('loc:yes');

        $intake = $this->intake();
        $this->assertSame(['awaiting_admin', 'area', true], [$intake->status, $intake->admin_reason, $intake->out_of_area]);
        $this->assertStringContainsString('sekitar 40,8 km', $this->lastBot());
        $this->assertStringContainsString('Admin akan konfirmasi', $this->lastBot());
        $alert = $this->alerts('intake_area')->first();
        $this->assertStringContainsString('40,8 km dari depot/cabang terdekat', $alert->body);
        $this->assertStringContainsString('radius 10 km', $alert->body);
        $this->assertStringContainsString('/chat-orders?intake=' . $intake->ulid, $alert->url);

        $this->say('ditunggu ya'); // while waiting: "still being checked", no AI call
        $calls = count($this->ai->calls);
        $this->assertStringContainsString('Masih dicek admin', $this->lastBot());

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/approve-area")->assertOk();
        $this->assertStringContainsString('atas nama siapa', $this->lastBot()); // the bot goes on
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertSame($calls, count($this->ai->calls));
    }

    public function test_an_item_without_a_catalogue_price_is_priced_by_the_admin(): void
    {
        [, $owner] = $this->shop();
        $this->say('ada le minerale galon?');
        $this->ai->will($this->items(['catalogue_id' => null, 'text' => 'le minerale galon', 'quantity' => 2], ['catalogue_id' => 999999, 'text' => 'gas', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->shareLocation(-6.9150, 107.7000);
        $this->tap('loc:yes');
        $this->ai->will(['intent' => 'order', 'customer_name' => 'Rina']);
        $this->say('Rina');

        $intake = $this->intake();
        $this->assertSame(['awaiting_admin', 'price'], [$intake->status, $intake->admin_reason]);
        $this->assertSame([null, null], array_column($intake->items, 'unit_price')); // an id outside the catalogue is not trusted either
        $this->assertStringContainsString('admin cek dulu ketersediaan dan harganya', $this->lastBot());
        $this->assertCount(1, $this->alerts('intake_price'));

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices", ['prices' => [0 => 0]])->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices", ['prices' => [0 => 19000, 1 => 23000]])->assertOk();

        $this->assertSame('awaiting_confirmation', $this->intake()->status);
        $this->assertStringContainsString('le minerale galon × 2 — Rp 38.000', $this->lastBot());
        $this->assertStringContainsString('Total: Rp 61.000', $this->lastBot());
        $this->assertSame(['admin', 'admin'], array_column($this->intake()->items, 'price_source'));
    }

    public function test_a_correction_at_the_summary_sends_a_new_summary(): void
    {
        [, $owner] = $this->shop();
        $this->toSummary($owner);
        $this->ai->will(['intent' => 'order', 'items' => [['catalogue_id' => $this->galon, 'text' => 'galonnya', 'quantity' => 3, 'unit' => null, 'action' => 'set']],
                         'notes' => 'taruh depan pagar', 'delivery_date' => '2026-12-08']);
        $this->say('eh galonnya jadi 3 ya, antar besok aja taruh depan pagar');

        $this->assertStringContainsString('Aqua Galon 19L (galon) × 3 — Rp 60.000', $this->lastBot());
        $this->assertStringContainsString('Total: Rp 82.000', $this->lastBot());
        $this->assertStringContainsString('Diantar: Besok, Selasa, 8 Des 2026', $this->lastBot());
        $this->assertStringContainsString('Catatan: taruh depan pagar', $this->lastBot());

        $this->ai->will(['intent' => 'order', 'items' => [['catalogue_id' => $this->gas, 'text' => 'gasnya', 'quantity' => null, 'unit' => null, 'action' => 'remove']]]);
        $this->say('gasnya gak jadi');
        $this->assertStringNotContainsString('Gas Elpiji', $this->lastBot());
        $this->assertStringContainsString('Total: Rp 60.000', $this->lastBot());

        $this->tap('confirm:yes', 'Ya, pesan');
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
        $this->assertSame('2026-12-08', $order->requested_delivery_date->format('Y-m-d'));
        $this->assertStringContainsString('taruh depan pagar', $order->delivery_notes);
    }

    public function test_a_transfer_waits_for_the_proof_photo_and_an_owner_or_admin_marking_it_paid(): void
    {
        [$merchant, $owner] = $this->shop(['intake_transfer_enabled' => true, 'intake_bank_details' => "BCA 123456789\na.n. Toko Segar"]);
        $this->toSummary($owner);
        $this->assertSame([], array_filter($this->bot(), fn ($b) => str_contains($b, 'Ringkasan'))); // asks the payment first
        $this->assertStringContainsString('Pembayarannya mau pakai apa', $this->lastBot());
        $this->assertSame(['pay:cod', 'pay:transfer'], array_column(array_column($this->lastBotPayload()['interactive']['action']['buttons'], 'reply'), 'id'));

        $this->tap('pay:transfer', 'Transfer bank');
        $this->assertStringContainsString('💳 Transfer bank', $this->lastBot());
        $this->tap('confirm:yes', 'Ya, pesan');
        $this->assertStringContainsString("Silakan transfer *Rp 62.000* ke:\nBCA 123456789", $this->lastBot());
        $this->assertSame('awaiting_payment', $this->intake()->status);
        $this->assertNull($this->intake()->order_id); // no order before the payment is checked

        $this->photo();
        $intake = $this->intake();
        $this->assertSame('payment_review', $intake->status);
        $this->assertStringContainsString('Bukti transfer sudah kami terima', $this->lastBot());
        Storage::disk('local')->assertExists($intake->payment_proof_path);
        $this->assertStringContainsString("intakes/{$merchant->id}/{$intake->ulid}/", $intake->payment_proof_path);
        $alert = $this->alerts('intake_payment')->first();
        $this->assertStringContainsString('bukti transfer Rp 62.000', $alert->body);
        $this->assertStringContainsString('/chat-orders?intake=' . $intake->ulid, $alert->url);

        $proof = $this->actingAs($owner)->get("/api/v1/whatsapp/intakes/{$intake->ulid}/proof");
        $proof->assertOk();
        $this->assertSame('JPEG-BYTES', $proof->streamedContent());

        foreach (['kasir', 'merchant_ops'] as $role) {
            $user = User::factory()->create(['role' => $role, 'merchant_id' => $merchant->id]);
            $this->actingAs($user)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/mark-paid")->assertForbidden();
        }
        $admin = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->actingAs($admin)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/mark-paid")->assertOk()->assertJsonPath('data.status', 'completed');

        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
        $this->assertSame(['transfer', $admin->id], [$order->payment_method, $this->intake()->paid_by]);
        $this->assertStringContainsString('Pembayaran sudah diterima', $this->lastBot());
        $this->actingAs($admin)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/mark-paid")->assertStatus(422); // only once
    }

    public function test_admin_replies_pause_the_bot_and_commands_start_resume_and_stop_it(): void
    {
        [, $owner] = $this->shop(['unanswered_minutes' => 10]);
        $this->say('kak galon 2 ya');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->appReply('Baik kak, saya bantu catat pesanannya ya 😊 #order'); // inside a sentence: the customer sees it
        $intake = $this->intake();
        $this->assertSame(['admin_command', 'collecting'], [$intake->started_by, $intake->status]);
        $this->assertSame(['kak galon 2 ya'], $this->ai->calls[0]['messages']); // the order written before the command
        $this->assertStringContainsString('kirim lokasi', $this->lastBot());

        $this->appReply('sebentar ya kak saya cek stoknya dulu'); // a normal reply: the admin takes over
        $this->assertSame(['handed_over', 'admin_replied'], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertCount(0, $this->alerts('intake_handover')); // the admin is already there
        $sent = count($this->bot());

        $this->say('ok kak ditunggu');
        $this->assertCount($sent, $this->bot()); // the bot stays quiet; the normal flow runs
        $this->assertNotNull($this->conversation()->unanswered_since);

        $this->appReply('stok ada kak, lanjut dibantu asisten kami ya #bot');
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertStringContainsString('kirim lokasi', $this->lastBot()); // carries on where it was

        $this->appReply('maaf kak, dibatalkan dulu ya #stop');
        $this->assertSame('cancelled', $this->intake()->status);
        $this->say('halo?');
        $this->assertCount($sent + 1, $this->bot());
    }

    public function test_after_three_unclear_answers_to_the_same_question_the_admin_takes_over(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo');
        $this->ai->will(['intent' => 'smalltalk']);
        $this->startOrder($owner);
        foreach (['hmm', 'apa ya', 'bingung'] as $text) {
            $this->ai->will(['intent' => 'other']);
            $this->say($text);
        }
        $intake = $this->intake();
        $this->assertSame(['handed_over', 'no_answer_items'], [$intake->status, $intake->handover_reason]);
        $this->assertSame(3, substr_count(implode("\n", $this->bot()), 'Mau pesan apa saja')); // asked, then 2 retries
        $this->assertStringContainsString('admin kami yang lanjut bantu', $this->lastBot());
        $alert = $this->alerts('intake_handover')->first();
        $this->assertStringContainsString('bot sudah 3x bertanya (items)', $alert->body);
    }

    public function test_it_switches_to_bu_or_pak_on_request_and_never_claims_to_be_human(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo');
        $this->ai->will(['intent' => 'smalltalk']);
        $this->startOrder($owner);
        $this->ai->will(['intent' => 'question', 'asks_if_bot' => true, 'salutation' => 'bu']);
        $this->say('ini bot ya? panggil bu aja');

        $said = implode("\n", $this->bot());
        $this->assertStringContainsString('Saya asisten otomatis dari Toko Segar Bu', $said);
        $this->assertSame('bu', $this->intake()->salutation);
        $this->assertStringContainsString('berapa jumlahnya Bu?', $this->lastBot());

        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]) + ['salutation' => 'kak']);
        $this->say('galon 1 ya kak'); // the customer calling the shop "kak" keeps "Bu"
        $this->assertSame('bu', $this->intake()->salutation);
        $this->assertStringContainsString('pengantarannya Bu?', $this->lastBot());
        $this->assertStringNotContainsString(' kak', $this->lastBot());

        $this->ai->will(['intent' => 'other', 'salutation' => 'kak']);
        $this->say('panggil kak aja deh');
        $this->assertSame('kak', $this->intake()->salutation);
    }

    public function test_silence_sends_one_reminder_after_an_hour_and_expires_after_six(): void
    {
        [, $owner] = $this->shop();
        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);

        $this->later(59);
        $this->assertStringNotContainsString('mau dilanjut', $this->lastBot());
        $this->later(2);
        $this->assertStringContainsString('Kak, pesanannya mau dilanjut?', $this->lastBot());
        $this->later(120);
        $this->assertSame(1, substr_count(implode("\n", $this->bot()), 'mau dilanjut')); // one reminder only
        $this->assertSame('collecting', $this->intake()->status);

        $this->later(180); // six hours after the question
        $this->assertSame('expired', $this->intake()->status);
        $alert = $this->alerts('intake_expired')->first();
        $this->assertStringContainsString('tidak membalas 6 jam', $alert->body);
        $this->assertStringContainsString('Aqua Galon 19L (galon) × 1', $alert->body);
    }

    public function test_a_customer_answer_restarts_the_silence_clock(): void
    {
        [, $owner] = $this->shop();
        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->later(50);
        $this->shareLocation(-6.9150, 107.7000);
        $this->later(20); // 70 minutes after the first question, 20 after the second
        $this->assertSame(0, substr_count(implode("\n", $this->bot()), 'mau dilanjut'));
        $this->later(45);
        $this->assertSame(1, substr_count(implode("\n", $this->bot()), 'mau dilanjut'));
    }

    public function test_the_monthly_ai_budget_hands_the_chat_to_the_admin(): void
    {
        [$merchant, $owner] = $this->shop(['intake_ai_budget_usd' => 2]);
        AiUsageLog::create(['merchant_id' => $merchant->id, 'provider' => 'openai', 'model' => 'gpt-5-mini', 'purpose' => 'extract', 'cost_usd' => 2.0]);
        $this->say('pesan galon 2');
        $this->startOrder($owner);

        $this->assertSame([], $this->ai->calls);
        $this->assertSame(['handed_over', 'budget'], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertStringContainsString('admin kami yang lanjut bantu', $this->lastBot());
        $this->assertStringContainsString('batas biaya AI bulan ini sudah tercapai', $this->alerts('intake_handover')->first()->body);

        // last month's spending does not count
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'Asia/Jakarta'));
        $this->assertEquals(0, AiUsageLog::spentThisMonth($merchant->id, 'Asia/Jakarta'));
    }

    public function test_an_ai_failure_hands_over_and_is_logged(): void
    {
        [, $owner] = $this->shop();
        $this->say('pesan galon 2');
        $this->ai->fails('OpenAI error 503: overloaded');
        $this->startOrder($owner);

        $this->assertSame(['handed_over', 'ai_error'], [$this->intake()->status, $this->intake()->handover_reason]);
        $log = AiUsageLog::withoutGlobalScope(MerchantScope::class)->firstOrFail();
        $this->assertFalse($log->success);
        $this->assertStringContainsString('overloaded', $log->error);
        $this->assertCount(1, $this->alerts('intake_handover'));
    }

    public function test_while_the_bot_works_it_answers_instead_of_the_other_replies_and_tracking_questions_still_get_the_link(): void
    {
        [$merchant, $owner] = $this->shop(['auto_reply_enabled' => true, 'unanswered_minutes' => 10]);
        $order = $this->orderFor($merchant, ['status' => 'assigned', 'customer_phone' => '0812-0000-1234']);
        $this->say('kak mau tanya dong'); // normal flow: the unanswered clock starts
        $this->assertNotNull($this->conversation()->unanswered_since);
        $this->ai->will(['intent' => 'smalltalk']);
        $this->startOrder($owner);
        $this->assertNull($this->conversation()->unanswered_since); // the bot's question answered the customer

        $this->say('mau tambah pesan lagi'); // goes to the bot only
        $this->assertNull($this->conversation()->unanswered_since);

        $this->ai->will(['intent' => 'tracking']);
        $this->say('pesanan yang tadi sampai mana kak');
        $reply = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->firstOrFail();
        $this->assertSame($order->id, $reply->order_id);
        $this->assertStringContainsString('/track/', $reply->body);
    }

    public function test_merchants_never_see_or_touch_each_others_chat_orders(): void
    {
        [, $ownerA] = $this->shop();
        $this->say('pesan galon');
        $this->ai->will(['intent' => 'order']);
        $this->startOrder($ownerA);
        $intake = $this->intake();

        [, $ownerB] = $this->shop([], '2222', 'secret-b');
        foreach (['get' => '', 'post' => ['/approve-area', '/mark-paid', '/resume', '/cancel', '/prices']] as $method => $paths) {
            foreach ((array) $paths as $path) {
                $this->actingAs($ownerB)->json(strtoupper($method), "/api/v1/whatsapp/intakes/{$intake->ulid}{$path}", ['prices' => [1]])->assertNotFound();
            }
        }
        $this->actingAs($ownerB)->postJson("/api/v1/whatsapp/chats/{$this->conversation()->id}/start-order")->assertNotFound();
        $this->actingAs($ownerB)->getJson('/api/v1/whatsapp/intakes')->assertOk()->assertJsonCount(0, 'data.intakes');
        $this->actingAs($ownerB)->getJson('/api/v1/whatsapp/chats')->assertOk()->assertJsonCount(0, 'data.chats');

        // the same customer writing to merchant B does not reach merchant A's bot
        $before = count($this->ai->calls);
        $this->say('galon 2', '2222', 'secret-b');
        $this->assertSame($before, count($this->ai->calls));
        $this->assertSame(1, WaIntake::withoutGlobalScope(MerchantScope::class)->count());
    }

    public function test_customer_keywords_start_the_bot_only_with_their_switch_on_and_when_the_model_reads_an_order(): void
    {
        [$merchant] = $this->shop();
        $this->say('mau pesan galon 2 dong');
        $this->assertSame([], $this->ai->calls); // switch off: nothing
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count());

        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_keywords_enabled' => true]);
        $this->ai->will(['intent' => 'tracking']);
        $this->say('pesanan saya kok belum datang');
        $this->assertCount(1, $this->ai->calls); // asked the model, which read a tracking question
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count());

        $this->ai->will(['intent' => 'order']);
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('mau pesan galon 2 dong');
        $intake = $this->intake();
        $this->assertSame('keyword', $intake->started_by);
        $this->assertSame(['mau pesan galon 2 dong'], $this->ai->calls[2]['messages']);
        $this->assertStringContainsString('kirim lokasi', $this->lastBot());
        $this->assertSame(2, $intake->ai_calls); // the classification is billed to the intake too
    }

    public function test_a_returning_customer_is_offered_the_saved_address(): void
    {
        [$merchant, $owner] = $this->shop();
        Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Bu Sari', 'phone' => '0812-0000-1234',
            'default_address' => 'Jl. Mawar 3', 'default_latitude' => -6.912, 'default_longitude' => 107.695, 'location_source' => 'manual_pin']);
        $this->say('galon 2 kak');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->startOrder($owner);

        $this->assertStringContainsString("Diantar ke alamat biasa ya kak?\n📍 Jl. Mawar 3", $this->lastBot());
        $this->tap('saved:yes', 'Ya, alamat ini');
        $this->assertStringContainsString('Ringkasan pesanan', $this->lastBot()); // known customer: no name question, COD only
        $this->assertStringNotContainsString('Atas nama', $this->lastBot());
        $this->tap('confirm:yes');
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
        $this->assertSame(['Bu Sari', 'Jl. Mawar 3'], [$order->customer_name, $order->delivery_address]);
        $this->assertSame(1, Customer::withoutGlobalScope(MerchantScope::class)->count());
    }

    public function test_a_customer_added_after_the_chat_began_is_recognised_by_phone(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->say('halo kak'); // the chat exists before the customer does
        $this->assertNull($this->conversation()->customer_id);
        $customer = Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Rina Uji Coba', 'phone' => '081200001234',
            'default_address' => 'Alun-alun Garut', 'default_latitude' => -7.2135, 'default_longitude' => 107.9046, 'location_source' => 'manual_pin']);
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);

        $this->assertSame($customer->id, $this->intake()->customer_id);
        $this->assertSame($customer->id, $this->conversation()->customer_id);
        $this->assertStringContainsString("Diantar ke alamat biasa ya kak?\n📍 Alun-alun Garut", $this->lastBot());
        $this->tap('saved:yes');
        $this->assertSame(['awaiting_admin', 'area'], [$this->intake()->status, $this->intake()->admin_reason]); // 40,8 km: outside the 10 km radius
    }

    public function test_online_payment_through_the_merchants_midtrans_sandbox(): void
    {
        [, $owner] = $this->shop(['intake_cod_enabled' => false, 'payment_gateway_enabled' => true, 'payment_gateway' => 'midtrans',
                                  'payment_gateway_server_key' => 'SB-Mid-server-test', 'payment_gateway_sandbox' => true]);
        $this->toSummary($owner);
        $this->assertStringContainsString('QRIS / e-wallet', $this->lastBot()); // the only method: no question
        $this->tap('confirm:yes');
        $this->assertStringContainsString('https://app.sandbox.midtrans.com/snap/v4/redirection/snap-1', $this->lastBot());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'app.sandbox.midtrans.com/snap/v1/transactions')
            && $r['transaction_details']['gross_amount'] === 62000 && $r['enabled_payments'] === ['other_qris', 'gopay', 'shopeepay']);

        $intake = $this->intake();
        $notification = ['order_id' => 'WA-' . $intake->ulid, 'status_code' => '200', 'gross_amount' => '62000.00', 'transaction_status' => 'settlement'];
        $this->postJson('/api/webhooks/payments/midtrans', $notification + ['signature_key' => 'forged'])->assertForbidden();
        $this->assertNull($this->intake()->order_id);

        $signature = hash('sha512', $notification['order_id'] . '200' . '62000.00' . 'SB-Mid-server-test');
        $this->postJson('/api/webhooks/payments/midtrans', $notification + ['signature_key' => $signature])->assertOk();
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
        $this->assertSame('qris', $order->payment_method);
        $this->assertStringContainsString('Pesanan sudah dicatat', $this->lastBot());
    }

    public function test_settings_keep_the_bot_off_by_default_and_validate_payments(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $intake = $this->actingAs($owner)->getJson('/api/v1/whatsapp/settings')->assertOk()->json('data.intake');
        $this->assertSame([false, false, true, false, false, 2.0], [$intake['intake_enabled'], $intake['intake_keywords_enabled'],
            $intake['intake_cod_enabled'], $intake['intake_transfer_enabled'], $intake['payment_gateway_enabled'], (float) $intake['intake_ai_budget_usd']]);

        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['intake_transfer_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('intake_bank_details');
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['payment_gateway_enabled' => true, 'payment_gateway' => 'midtrans',
            'payment_gateway_server_key' => 'Mid-server-LIVE'])->assertStatus(422)->assertJsonValidationErrors('payment_gateway_server_key');
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['payment_gateway_sandbox' => false])->assertStatus(422);

        $saved = $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['intake_enabled' => true, 'payment_gateway' => 'midtrans',
            'payment_gateway_server_key' => 'SB-Mid-server-abc', 'intake_ai_budget_usd' => 3.5])->assertOk();
        $this->assertTrue($saved->json('data.intake.has_gateway_server_key'));
        $this->assertStringNotContainsString('SB-Mid-server-abc', $saved->getContent()); // never sent back
        $this->assertNotSame('SB-Mid-server-abc', DB::table('tenant_wa_settings')->where('merchant_id', $merchant->id)->value('payment_gateway_server_key')); // encrypted
        $this->actingAs(User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]))
            ->putJson('/api/v1/whatsapp/settings', ['intake_enabled' => false])->assertForbidden(); // settings stay owner-only
    }

    public function test_the_chat_orders_menu_appears_only_where_the_bot_is_on(): void
    {
        [$on, $ownerOn] = $this->shop();
        [, $ownerOff] = $this->merchantWithWhatsApp([], '3333', 'secret-c');
        $this->actingAs($ownerOn)->getJson('/api/v1/features')->assertJsonPath('data.chat_orders', true);
        $this->actingAs($ownerOff)->getJson('/api/v1/features')->assertJsonPath('data.chat_orders', false);
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'merchant_id' => $on->id]))
            ->getJson('/api/v1/whatsapp/intakes')->assertForbidden(); // the cashier role does not handle chat orders
    }

    private function later(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true]);
    }
}
