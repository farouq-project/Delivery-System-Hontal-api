<?php

namespace Tests\Feature\WhatsApp;

use App\Models\AdminAlert;
use App\Models\AiUsageLog;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\OrderLineItem;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Intake\Ai\OrderExtractor;
use App\Services\Intake\IntakeReplies;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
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
    /** The next sends that fail at Meta with #131000 (retryable) */
    private int $graphFailures = 0;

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
        if ($this->graphFailures > 0 && str_contains($url, '/messages') && !isset($r['status'])) {
            $this->graphFailures--;
            return Http::response(['error' => ['message' => '(#131000) Something went wrong', 'type' => 'OAuthException', 'code' => 131000]], 400);
        }
        return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => self::CUSTOMER]], 'messages' => [['id' => 'wamid.' . uniqid('', true)]]]);
    }

    // ── Setup helpers ──

    private function shop(array $settings = [], string $phoneNumberId = '1111', string $secret = 'secret-a'): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp($settings + ['auto_reply_enabled' => false, 'intake_enabled' => true,
            'intake_reply_delay_min' => 0, 'intake_reply_delay_max' => 0], $phoneNumberId, $secret); // answers at once (the delay has its own test)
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
        $this->say('halo kak mau pesan'); // an opener: no model call
        $this->startOrder($owner);
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'aqua galon', 'quantity' => 2], ['catalogue_id' => $this->gas, 'text' => 'gas 3kg', 'quantity' => 1]));
        $this->say('aqua galon 2 sama gas 3kg 1');
        $this->shareLocation(-6.9150, 107.7000);
        $this->tap('loc:yes', 'Benar');
        $this->ai->will(['intent' => 'order', 'address_text' => 'Blok C7 No. 4, pagar hijau']);
        $this->say('blok C7 no 4, pagar hijau');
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
        $this->assertSame('Halo kak 😊 Mau pesan apa kak?', $bot[0]); // the default greeting, no "asisten otomatis", no example
        $this->assertStringNotContainsString('asisten otomatis', implode("\n", $bot));
        $this->assertStringContainsString('kirim lokasi', $bot[1]);
        // the prices and the total first, then the address
        $this->assertStringStartsWith("• Aqua Galon 19L (galon) × 2 — Rp 40.000\n• Gas Elpiji 3 kg (tabung) × 1 — Rp 22.000\nTotal Rp 62.000 ya kak.\n\nMau dikirim ke alamat mana kak?", $bot[1]);
        $this->assertSame('location_request_message', WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->orderBy('id')->skip(1)->first()->payload['interactive']['type']);
        $this->assertStringContainsString('Jl. Contoh No. 1, Ujungberung', $bot[2]); // reverse geocoded
        $this->assertStringContainsString('Boleh ditambah detail alamatnya kak?', $bot[3]); // asked once after a shared location
        $this->assertStringContainsString('atas nama siapa', $bot[4]);
        $summary = $bot[5];
        $this->assertStringContainsString("📍 Jl. Contoh No. 1, Ujungberung, Bandung\n🏠 Blok C7 No. 4, pagar hijau", $summary);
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
        $this->assertSame(['Jl. Contoh No. 1, Ujungberung, Bandung', 'Blok C7 No. 4, pagar hijau', 'Chat WhatsApp'],
            [$order->delivery_address, $order->address_detail, $order->cashier_name]);
        // the product lines with the price at order time
        $lines = OrderLineItem::withoutGlobalScope(MerchantScope::class)->where('delivery_order_id', $order->id)->orderBy('position')->get();
        $this->assertSame([['Aqua Galon 19L', 'galon', 2.0, 20000.0, 40000.0, 'chat'], ['Gas Elpiji 3 kg', 'tabung', 1.0, 22000.0, 22000.0, 'chat']],
            $lines->map(fn ($l) => [$l->name, $l->unit, $l->quantity, $l->unit_price, $l->line_total, $l->source])->all());
        $this->assertSame($order->customer_id, $lines->first()->customer_id);
        $this->assertSame('2026-12-07', $order->requested_delivery_date->format('Y-m-d'));
        $this->assertEqualsWithDelta(-6.9150, $order->delivery_latitude, 0.00001);
        $customer = Customer::withoutGlobalScope(MerchantScope::class)->findOrFail($order->customer_id);
        $this->assertSame(['Budi', 'manual_pin', 'Jl. Contoh No. 1, Ujungberung, Bandung (Blok C7 No. 4, pagar hijau)'],
            [$customer->customer_name, $customer->location_source, $customer->default_address]);
        $this->assertEqualsWithDelta(107.7000, $customer->default_longitude, 0.00001);
        $this->assertStringContainsString("No. {$order->order_number}", $this->lastBot());
        $this->assertSame($customer->id, $this->conversation()->customer_id);

        // AI usage: 3 calls (the products, the details, the name; "halo kak mau pesan" needs none), tracked per intake and per merchant
        $this->assertSame(3, $intake->ai_calls);
        $this->assertSame(3, AiUsageLog::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $intake->id)->count());
        $this->assertEqualsWithDelta(3 * (1000 * 0.25 + 200 * 2) / 1_000_000, $intake->ai_cost_usd, 0.000001);
        // the earlier message was read when the intake started, and is the context of the next one
        $this->assertSame(['aqua galon 2 sama gas 3kg 1'], $this->ai->calls[0]['messages']);
        $this->assertSame([['from' => 'customer', 'text' => 'halo kak mau pesan'], ['from' => 'shop', 'text' => 'Halo kak 😊 Mau pesan apa kak?']],
            $this->ai->calls[0]['history']);
        $this->assertSame('Toko Segar', $this->ai->calls[0]['shop']);
        $this->assertSame([['id' => $this->galon, 'name' => 'Aqua Galon 19L (galon)'], ['id' => $this->gas, 'name' => 'Gas Elpiji 3 kg (tabung)']], $this->ai->calls[0]['catalogue']);

        // An ordinary order: the Stage 1 notification goes out when a driver is assigned
        app(OrderService::class)->transition($order, 'assigned', $owner, ['driver_id' => $this->driverFor($merchant)->id]);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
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
        // the shared pin's address, and what the customer typed kept as the details (not asked again)
        $this->assertSame(['sharelock', 'Jl. Contoh No. 1, Ujungberung, Bandung', 'Jl. Melati No. 5 Ujungberung'],
            [$intake->location_source, $intake->address, $intake->address_detail]);
        $this->assertStringNotContainsString('detail alamat', implode("\n", $this->bot()));
    }

    /** A shared pin, then the customer corrects it in words ("bukan kak, alamatnya …") */
    private function pinThenCorrection(string $words, ?array $geocode): void
    {
        [, $owner] = $this->shop();
        if ($geocode) {
            $this->geocodes[$words] = $geocode;
        }
        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->shareLocation(-6.9140, 107.6960);
        $this->assertStringContainsString('Jl. Contoh No. 1, Ujungberung', $this->lastBot());
        $this->ai->will(['intent' => 'reject', 'address_text' => $words]);
        $this->say("oh bukan kak, alamatnya {$words}");
    }

    public function test_a_written_address_near_the_shared_pin_keeps_the_pin_and_becomes_the_drivers_note(): void
    {
        $this->pinThenCorrection('Jl. Wangsa Kencana No. 5', ['formatted_address' => 'Jl. Wangsa Kencana No.5, Ujungberung, Bandung', 'place_id' => 'w5',
            'geometry' => ['location' => ['lat' => -6.9143, 'lng' => 107.6963], 'location_type' => 'ROOFTOP'], 'types' => ['street_address']]); // about 45 m away

        $intake = $this->intake();
        $this->assertNotNull($intake->location_confirmed_at); // no loop: not asked to share the location again
        $this->assertSame(['sharelock', -6.914, 107.696, 'Jl. Wangsa Kencana No. 5'],
            [$intake->location_source, round((float) $intake->latitude, 4), round((float) $intake->longitude, 4), $intake->address_detail]);
        $said = implode("\n", $this->bot());
        $this->assertStringContainsString("Siap kak, lokasinya tetap dari pin tadi ya 😊\n📝 Catatan untuk kurir: Jl. Wangsa Kencana No. 5", $said);
        $this->assertSame(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->get()
            ->filter(fn ($m) => ($m->payload['interactive']['type'] ?? null) === 'location_request_message')->count()); // only the first question
    }

    public function test_a_written_address_far_from_the_shared_pin_is_proposed_with_the_note(): void
    {
        $this->pinThenCorrection('Jl. Melati No. 5 Ujungberung', ['formatted_address' => 'Jl. Melati No.5, Ujungberung, Bandung', 'place_id' => 'm5',
            'geometry' => ['location' => ['lat' => -6.9230, 'lng' => 107.7100], 'location_type' => 'ROOFTOP'], 'types' => ['street_address']]); // about 1.8 km away

        $intake = $this->intake();
        $this->assertSame(['geocoded', 'location_confirm', 'Jl. Melati No. 5 Ujungberung'], [$intake->location_source, $intake->pending_question, $intake->address_detail]);
        $this->assertNull($intake->location_confirmed_at);
        $pin = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->where('type', 'location')->latest('id')->firstOrFail();
        $this->assertEquals([-6.923, 107.71], [$pin->payload['location']['latitude'], $pin->payload['location']['longitude']]);
        $this->assertSame("Titik di peta di atas sudah sesuai kak?\n📝 Catatan untuk kurir: Jl. Melati No. 5 Ujungberung
[Sesuai] [Bukan, kirim lokasi]", $this->lastBot());

        $this->tap('loc:yes');
        $this->assertNotNull($this->intake()->location_confirmed_at);
    }

    public function test_a_written_address_not_on_the_map_keeps_the_pin_and_asks_once(): void
    {
        $this->pinThenCorrection('Gang Buntu dekat warung bu Imas', null);

        $intake = $this->intake();
        $this->assertSame(['sharelock', 'location_confirm', 'Gang Buntu dekat warung bu Imas'], [$intake->location_source, $intake->pending_question, $intake->address_detail]);
        $this->assertSame(-6.914, round((float) $intake->latitude, 4)); // the shared pin stays
        $this->assertSame("Alamatnya kami catat untuk kurir ya kak: Gang Buntu dekat warung bu Imas\nLokasinya tetap dari pin tadi, sudah pas kak?
[Sesuai] [Bukan, kirim lokasi]", $this->lastBot());
        $this->assertSame('button', $this->lastBotPayload()['interactive']['type']);

        $this->tap('loc:yes');
        $this->assertNotNull($this->intake()->location_confirmed_at);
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
        $this->assertStringContainsString('Boleh ditambah detail alamatnya', $this->lastBot()); // the bot goes on: details after a shared location
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertSame($calls, count($this->ai->calls));
    }

    public function test_a_product_that_is_not_in_the_catalogue_is_not_available_and_never_waits_for_the_admin(): void
    {
        // 26 Dec: "Sate" at a shop without sate was asked a quantity, then waited for an admin price, then went on
        [, $owner] = $this->shop();
        $this->say('Sate');
        $this->ai->will($this->items(['catalogue_id' => null, 'text' => 'Sate', 'quantity' => null]));
        $this->startOrder($owner);

        $reply = $this->lastBot();
        $this->assertStringContainsString('Maaf kak, Sate belum tersedia 🙏', $reply);
        $this->assertStringContainsString('• Aqua Galon 19L (galon) — Rp 20.000', $reply); // what the shop has
        $this->assertStringContainsString('Mau pesan yang mana kak?', $reply);
        $this->assertStringNotContainsString('berapa jumlahnya', implode("\n", $this->bot()));
        $intake = $this->intake();
        $this->assertSame(['collecting', 'items', []], [$intake->status, $intake->pending_question, $intake->items]);
        $this->assertCount(0, $this->alerts('intake_price'));

        // An id outside the catalogue is not trusted either; a product the shop has, ordered with it, goes on as usual
        $this->ai->will($this->items(['catalogue_id' => 999999, 'text' => 'gas melon', 'quantity' => 1], ['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('gas melon 1, galon 2');
        $this->assertStringContainsString('Maaf kak, gas melon belum tersedia', implode("\n", $this->bot()));
        $this->assertSame([$this->galon], array_column($this->intake()->items, 'catalogue_id'));
        $this->assertNotSame('awaiting_admin', $this->intake()->status);
        $this->assertCount(0, $this->alerts('intake_price'));
    }

    public function test_a_catalogue_product_without_a_price_waits_silently_for_the_admins_price_and_the_bot_carries_on(): void
    {
        [$merchant, $owner] = $this->shop();
        $lemin = $this->product($merchant, 'Le Minerale Galon', 'galon', 0);
        $bright = $this->product($merchant, 'Bright Gas', 'tabung', 0);
        $this->say('halo kak');
        $this->startOrder($owner);
        $greeted = count($this->bot());
        $this->ai->will($this->items(['catalogue_id' => $lemin, 'text' => 'le minerale galon', 'quantity' => 2], ['catalogue_id' => $bright, 'text' => 'bright gas', 'quantity' => 1]));
        $this->say('le minerale galon 2, bright gas 1');

        // The prices come before the address, so the admin is asked at once; the customer gets no reply yet
        $intake = $this->intake();
        $this->assertSame(['awaiting_admin', 'price'], [$intake->status, $intake->admin_reason]);
        $this->assertSame([null, null], array_column($intake->items, 'unit_price'));
        $this->assertCount($greeted, $this->bot()); // no "admin kami yang lanjut bantu", no quantity or price question
        $this->assertCount(1, $this->alerts('intake_price'));
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason); // the 5- and 30-minute reminders
        $this->ai->will(['intent' => 'smalltalk']);
        $this->say('kak?');
        $this->assertCount($greeted, $this->bot()); // still with the admin: no "masih dicek" either
        $this->assertSame('awaiting_admin', $this->intake()->status); // never paused: no Resume needed

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices", ['prices' => [0 => 0]])->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices", ['prices' => [0 => 19000, 1 => 23000]])->assertOk();
        $this->assertStringContainsString('Le Minerale (galon) × 2 — Rp 38.000', $this->lastBot());
        $this->assertStringContainsString("Total Rp 61.000 ya kak.\n\nMau dikirim ke alamat mana kak?", $this->lastBot());
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->where('attention_reason', WaMessage::BOT_UNKNOWN)->whereNull('resolved_at')->count()); // the admin acted: no more reminders
        $this->worker(6 * 60);
        $this->assertCount(0, $this->reminders());

        $this->shareLocation(-6.9150, 107.7000);
        $this->tap('loc:yes');
        $this->ai->will(['intent' => 'order', 'customer_name' => 'Rina']);
        $this->say('Rina');
        $this->assertSame('awaiting_confirmation', $this->intake()->status);
        $this->assertStringContainsString('Le Minerale (galon) × 2 — Rp 38.000', $this->lastBot()); // the catalogue name, not the raw words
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

    public function test_admin_replies_answer_what_came_before_and_the_bot_goes_on_and_commands_start_and_stop_it(): void
    {
        [, $owner] = $this->shop(['unanswered_minutes' => 10]);
        $this->say('kak galon 2 ya');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->appReply('Baik kak, saya bantu catat pesanannya ya 😊 #order'); // inside a sentence: the customer sees it
        $intake = $this->intake();
        $this->assertSame(['admin_command', 'collecting'], [$intake->started_by, $intake->status]);
        $this->assertSame(['kak galon 2 ya'], $this->ai->calls[0]['messages']); // the order written before the command
        $this->assertStringContainsString('kirim lokasi', $this->lastBot());

        // A normal reply: no pause, no quiet window, no Resume needed
        $this->appReply('sebentar ya kak saya cek stoknya dulu');
        $this->assertSame(['collecting', null], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertCount(0, $this->alerts('intake_handover')); // the admin is already there
        $sent = count($this->bot());

        // The customer's next message is answered as usual, straight away
        $this->shareLocation(-6.9150, 107.7000);
        $this->assertCount($sent + 1, $this->bot());
        $this->assertStringContainsString('Lokasinya di sini', $this->lastBot());

        $this->appReply('maaf kak, dibatalkan dulu ya #stop');
        $this->assertSame('cancelled', $this->intake()->status);
        $before = count($this->bot());
        $this->say('halo?');
        $this->assertCount($before, $this->bot());
    }

    public function test_the_bot_never_answers_what_the_admin_answered_and_handles_the_next_message(): void
    {
        [, $owner] = $this->shop(['intake_reply_delay_min' => 120, 'intake_reply_delay_max' => 120]);
        $this->say('Pagi kak');
        $this->startOrder($owner);
        $this->worker(3 * 60);
        $this->assertStringContainsString('Mau pesan apa', $this->lastBot());
        $sent = count($this->bot());
        $calls = count($this->ai->calls);

        // Something the bot cannot read: no reply, it waits for the admin
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('Kalau rokok ada kak?');
        $this->worker(3 * 60);
        $this->assertCount($sent, $this->bot());
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);

        // The admin answers from the WhatsApp app; meanwhile the customer had written again
        $this->say('kak?'); // (no model answer queued: it must never be read)
        $this->appReply('Maaf kak ga ada 😊🙏 Mau pesan yang lain kak?');
        $this->worker(3 * 60);
        $this->assertCount($sent, $this->bot()); // "kak?" was answered by the admin: the bot never reads it
        $this->assertSame($calls + 1, count($this->ai->calls));

        // Then the bot handles the customer again at once (after its usual delay): no quiet window
        $this->say('Ooh baik kak, adanya apa aja kak?');
        $this->worker(3 * 60);
        $this->assertCount($sent + 1, $this->bot());
        $this->assertStringContainsString('Aqua Galon 19L (galon) — Rp 20.000', $this->lastBot());
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => null]));
        $this->say('Mau pesan galon bisa kak?');
        $this->worker(3 * 60);
        $this->assertStringContainsString('Untuk Aqua Galon 19L (galon), berapa jumlahnya', $this->lastBot());
        $this->assertSame('collecting', $this->intake()->status);
    }

    public function test_several_messages_read_together_get_the_product_list_and_the_order_is_read(): void
    {
        [, $owner] = $this->shop(['intake_reply_delay_min' => 120, 'intake_reply_delay_max' => 120]);
        $this->say('Pagi kak');
        $this->startOrder($owner);
        $this->worker(3 * 60);
        $sent = count($this->bot());

        $this->say('Ooh baik kak, adanya apa aja kak?');
        $this->say('Ada produk apa aja kak?');
        $this->ai->will($this->items(['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => null]));
        $this->say('Mau pesan gas bisa kak?');
        $this->worker(3 * 60);

        $this->assertSame(['Mau pesan gas bisa kak?'], last($this->ai->calls)['messages']); // only the order goes to the model
        $new = array_slice($this->bot(), $sent);
        $this->assertCount(2, $new);
        $this->assertStringContainsString('Gas Elpiji 3 kg (tabung) — Rp 22.000', $new[0]); // the list, once
        $this->assertStringContainsString('Untuk Gas Elpiji 3 kg (tabung), berapa jumlahnya', $new[1]);
    }

    public function test_after_three_unclear_answers_to_the_same_question_the_admin_takes_over(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo');
        $this->startOrder($owner);
        foreach (['hmm', 'apa ya', 'bingung'] as $text) {
            $this->ai->will(['intent' => 'other']);
            $this->say($text);
        }
        $intake = $this->intake();
        $this->assertSame(['handed_over', 'no_answer_items'], [$intake->status, $intake->handover_reason]);
        $this->assertSame(3, substr_count(implode("\n", $this->bot()), 'Mau pesan apa')); // asked, then 2 retries
        $this->assertStringContainsString('admin kami yang lanjut bantu', $this->lastBot());
        $alert = $this->alerts('intake_handover')->first();
        $this->assertStringContainsString('bot sudah 3x bertanya (items)', $alert->body);
    }

    public function test_it_switches_to_bu_or_pak_on_request_and_never_claims_to_be_human(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo');
        $this->startOrder($owner);
        $this->ai->will(['intent' => 'question', 'asks_if_bot' => true, 'salutation' => 'bu']);
        $this->say('ini bot ya? panggil bu aja');

        $said = implode("\n", $this->bot());
        $this->assertStringContainsString('Iya Bu, kami sistem otomatis yang bantu toko Toko Segar mencatat pesanan 😊 Tapi admin toko standby kalau Ibu mau pesan langsung ke admin.', $said);
        $this->assertSame('bu', $this->intake()->salutation);
        $this->assertStringContainsString('Mau pesan apa Bu?', $this->lastBot());

        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]) + ['salutation' => 'kak']);
        $this->say('galon 1 ya kak'); // the customer calling the shop "kak" keeps "Bu"
        $this->assertSame('bu', $this->intake()->salutation);
        $this->assertStringContainsString("Total Rp 20.000 ya Bu.\n\nMau dikirim ke alamat mana Bu?", $this->lastBot());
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

    public function test_a_spent_monthly_ai_budget_leaves_the_message_for_the_admin_and_the_bot_stays_on(): void
    {
        [$merchant, $owner] = $this->shop(['intake_ai_budget_usd' => 2]);
        AiUsageLog::create(['merchant_id' => $merchant->id, 'provider' => 'openai', 'model' => 'gpt-5-mini', 'purpose' => 'extract', 'cost_usd' => 2.0]);
        $this->say('pesan galon 2');
        $this->startOrder($owner);

        $this->assertSame([], $this->ai->calls);
        $this->assertSame(['collecting', null], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertSame([], $this->bot()); // no "admin kami yang lanjut bantu"
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason); // the admins are reminded
        $this->assertCount(0, $this->alerts('intake_handover'));

        // last month's spending does not count
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'Asia/Jakarta'));
        $this->assertEquals(0, AiUsageLog::spentThisMonth($merchant->id, 'Asia/Jakarta'));
    }

    public function test_an_ai_failure_leaves_the_message_for_the_admin_and_the_bot_reads_the_next_one(): void
    {
        [, $owner] = $this->shop();
        $this->say('pesan galon 2');
        $this->ai->fails('OpenAI error 404: The model `gpt-5-mini` has been deprecated');
        $this->startOrder($owner);

        $this->assertSame(['collecting', null], [$this->intake()->status, $this->intake()->handover_reason]); // no hand-over
        $this->assertSame([], $this->bot()); // no "admin kami yang lanjut bantu"
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);
        $log = AiUsageLog::withoutGlobalScope(MerchantScope::class)->firstOrFail();
        $this->assertFalse($log->success);
        $this->assertStringContainsString('deprecated', $log->error);
        $this->assertCount(0, $this->alerts('intake_handover'));
        $this->worker(5 * 60 + 1);
        $this->assertSame(['Pesan pelanggan belum dibalas (5 menit)'], $this->reminders()->all());

        // The AI answers again: the customer's next message is read as usual
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2 ya kak');
        $this->assertSame(['kirim lokasi'], array_values(array_filter(['kirim lokasi'], fn ($w) => str_contains($this->lastBot(), $w))));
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

        $this->assertSame("Aqua Galon 19L (galon) × 2 — Rp 40.000\nTotal Rp 40.000 ya kak.\n\nDiantar ke alamat biasa ya kak?\n📍 Jl. Mawar 3\n[Ya, alamat ini] [Alamat lain]",
            str_replace('Halo kak 😊' . "\n\n", '', $this->lastBot()));
        $this->assertSame('button', $this->lastBotPayload()['interactive']['type']);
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
        $this->say('halo kak, galon 1 ya'); // the chat exists before the customer does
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
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
    }

    // ── Polish after the live test ──

    public function test_the_greeting_is_the_merchants_own_text(): void
    {
        [, $owner] = $this->shop(['intake_greeting' => 'Selamat datang di {shop} kak 🙏 Mau order apa?']);
        $this->say('halo');
        $this->startOrder($owner);
        $this->assertSame('Selamat datang di Toko Segar kak 🙏 Mau order apa?', $this->bot()[0]);
    }

    public function test_probing_about_the_bot_hands_over_and_an_unanswerable_question_gets_no_reply_but_reminders(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        [, $owner] = $this->shop(['intake_bot_reply' => 'Iya kak, ini sistem otomatis {shop} 😊']);
        $this->say('halo');
        $this->startOrder($owner);
        $this->ai->will(['intent' => 'question', 'asks_if_bot' => true]);
        $this->say('ini bot ya?');
        $this->assertStringContainsString('Iya kak, ini sistem otomatis Toko Segar 😊', implode("\n", $this->bot()));
        $this->assertSame('collecting', $this->intake()->status);

        $sent = count($this->bot());
        $this->ai->will(['intent' => 'question', 'asks_if_bot' => true]);
        $this->say('pakai AI apa? siapa yang bikin?');
        $this->assertSame(['handed_over', 'bot_probe'], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertCount($sent, $this->bot()); // no "belum bisa jawab": the admin answers
        $this->assertCount(0, $this->alerts('intake_handover'));
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);

        // A question it cannot answer, in a new chat order: no reply, the bot goes on afterwards
        $this->appReply('#stop');
        $this->travel(1)->minute();
        $this->say('kak');
        $this->ai->will(['intent' => 'smalltalk']);
        $this->startOrder($owner);
        $sent = count($this->bot());
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('bisa kirim ke luar kota? ongkirnya berapa?');
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertCount($sent, $this->bot());
        $this->assertNotContains(IntakeReplies::DEFAULT_CANNOT_ANSWER, $this->bot());
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2 deh');
        $this->assertStringContainsString('Mau dikirim ke alamat mana kak?', $this->lastBot()); // the order goes on
        $this->assertNotNull($this->conversation()->fresh()->unanswered_since); // the bot's answer is not the admin's
    }

    public function test_answers_come_after_the_natural_delay_with_typing_and_several_messages_are_answered_together(): void
    {
        [, $owner] = $this->shop(['intake_reply_delay_min' => 120, 'intake_reply_delay_max' => 120]);
        Sleep::fake(syncWithCarbon: true);
        $this->say('halo kak');
        $this->startOrder($owner); // the first answer waits as well
        $this->assertSame([], $this->bot());
        $this->worker(110); // 2 minutes after "halo kak" (written at the start)
        $this->assertSame('Halo kak 😊 Mau pesan apa kak?', $this->lastBot());

        $t0 = now();
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2], ['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => 1]));
        $this->say('galon 2');
        $this->worker(60);
        $this->say('sama gas 1'); // still within the delay: answered together
        $this->assertCount(1, $this->bot());
        $this->worker(30); // picked up 40 s before it is due, it waits, shows "typing…" and answers on time
        $this->assertCount(2, $this->bot());
        $reply = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->latest('id')->first();
        $this->assertGreaterThanOrEqual(120, $t0->diffInSeconds($reply->created_at));
        $this->assertSame(["galon 2\nsama gas 1"], end($this->ai->calls)['messages']); // one AI call for both
        $this->assertCount(2, $this->intake()->items);
        Http::assertSent(fn (HttpRequest $r) => ($r['typing_indicator']['type'] ?? null) === 'text' && ($r['status'] ?? null) === 'read');
    }

    public function test_typing_and_the_read_mark_only_come_when_the_bot_answers(): void
    {
        [, $owner] = $this->shop(['intake_reply_delay_min' => 120, 'intake_reply_delay_max' => 120]);
        Sleep::fake(syncWithCarbon: true);
        // "typing…" is the same call that marks the customer's messages read (blue ticks)
        $calls = fn () => collect(Http::recorded())->map(fn ($pair) => isset($pair[0]['typing_indicator']) ? 'typing'
            : (isset($pair[0]['to']) ? 'message' : null))->filter()->values()->all();
        $this->say('Pagi kak');
        $this->startOrder($owner);
        $this->worker(3 * 60);
        $this->assertSame(['typing', 'message'], $calls()); // "typing…" just before the greeting
        $sent = count($this->bot());

        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('Kalau rokok ada kak?');
        $this->worker(3 * 60);
        $this->assertCount($sent, $this->bot()); // left for the admin: no reply…
        $this->assertSame(['typing', 'message'], $calls()); // …no "typing…", and the message stays unread

        $this->say('Ada produk apa aja kak?');
        $this->worker(3 * 60);
        $this->assertCount($sent + 1, $this->bot());
        $this->assertSame(['typing', 'message', 'typing', 'message'], $calls()); // answered: "typing…" first
    }

    public function test_at_a_shop_without_a_catalogue_unknown_items_get_a_clean_label_wait_for_the_admins_price_and_can_be_saved_as_products(): void
    {
        [$merchant, $owner] = $this->shop(['intake_transfer_enabled' => true, 'intake_bank_details' => 'BCA 1']);
        DB::table('product_units')->where('merchant_id', $merchant->id)->delete(); // no catalogue yet: the bot cannot know what is sold
        DB::table('products')->where('merchant_id', $merchant->id)->delete();
        Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Bu Sari', 'phone' => '081200001234',
            'default_address' => 'Jl. Mawar 3', 'default_latitude' => -6.912, 'default_longitude' => 107.695]);
        $this->say('telur omega 2 tray');
        $this->ai->will($this->items(['catalogue_id' => null, 'text' => 'telur omega 2 tray', 'quantity' => 2, 'unit' => 'tray']));
        $this->startOrder($owner);
        $this->tap('saved:yes');

        $intake = $this->intake();
        $this->assertSame('Telur Omega (tray)', $intake->items[0]['name']);
        $this->assertSame(['awaiting_admin', 'price'], [$intake->status, $intake->admin_reason]);
        $this->tap('pay:transfer'); // an old payment button does nothing while the price is missing
        $this->ai->will(['intent' => 'order', 'payment_method' => 'transfer']);
        $this->say('transfer aja ya');
        $this->assertSame('awaiting_admin', $this->intake()->status);
        $this->assertStringNotContainsString('Ringkasan', implode("\n", $this->bot()));
        $this->assertStringNotContainsString('Pembayarannya mau pakai apa', implode("\n", $this->bot()));

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices",
            ['prices' => [0 => ['price' => 58000, 'name' => 'Telur Omega', 'unit' => 'tray', 'save_as_product' => true]]])->assertOk();
        $this->assertStringContainsString('Telur Omega (tray) × 2 — Rp 116.000', $this->lastBot()); // transfer was chosen meanwhile
        $unit = DB::table('product_units as u')->join('products as p', 'p.id', '=', 'u.product_id')->where('u.merchant_id', $merchant->id)
            ->where('p.name', 'Telur Omega')->first(['u.id', 'u.unit_label', 'u.selling_price']);
        $this->assertSame(['tray', 58000.0], [$unit->unit_label, (float) $unit->selling_price]);
        $this->assertSame($unit->id, $this->intake()->items[0]['catalogue_id']); // known to the bot next time
    }

    public function test_mark_handled_lets_a_chat_order_that_waits_for_the_admin_go_and_the_bot_does_not_resume_by_itself(): void
    {
        [$merchant, $owner] = $this->shop();
        $free = $this->product($merchant, 'Galon Isi Ulang', 'galon', 0);
        $this->say('halo kak');
        $this->startOrder($owner);
        $this->ai->will($this->items(['catalogue_id' => $free, 'text' => 'galon isi ulang', 'quantity' => 2]));
        $this->say('galon isi ulang 2');
        $intake = $this->intake();
        $this->assertSame(['awaiting_admin', 'price'], [$intake->status, $intake->admin_reason]);

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/chats/{$intake->wa_conversation_id}/handled")->assertNoContent();
        $intake = $this->intake();
        $this->assertSame(['handed_over', 'admin_handled', null], [$intake->status, $intake->handover_reason, $intake->admin_reason]);
        $sent = count($this->bot());
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/prices", ['prices' => [0 => 7000]])->assertOk();
        $this->assertCount($sent, $this->bot()); // pricing it afterwards does not wake the bot up
    }

    /** A chat order made and confirmed: the order (pending, no driver yet) */
    private function orderPlaced(User $owner): DeliveryOrder
    {
        $this->toSummary($owner);
        $this->say('ya');
        return DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
    }

    public function test_after_the_order_a_change_request_is_passed_to_the_admin_and_never_changes_the_order(): void
    {
        [$merchant, $owner] = $this->shop();
        $order = $this->orderPlaced($owner);
        $sent = count($this->bot());

        $this->ai->will($this->items(['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => 2, 'action' => 'set']));
        $this->say('kalau belum diantar, gasnya jadi 2 ya kak');
        $this->assertEquals(62000, $order->fresh()->order_value); // never changed by the bot
        $this->assertSame($order->items, $order->fresh()->items);
        $this->assertSame(IntakeReplies::DEFAULT_CHANGE_REPLY, $this->lastBot()); // not "belum bisa jawab"
        $alert = $this->alerts('intake_change')->sole();
        $this->assertStringContainsString("pesanan {$order->order_number} (pending)", $alert->body);
        $this->assertStringContainsString('"kalau belum diantar, gasnya jadi 2 ya kak"', $alert->body);
        $this->assertStringContainsString('/orders?search=' . $order->order_number, $alert->url);
        $this->assertSame(1, $this->intake()->followup_ai_calls);

        // Date and address changes too; the merchant's own text
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_change_reply' => 'Siap kak, admin cek dulu ya 🙏']);
        $this->ai->will(['intent' => 'order', 'address_text' => 'Blok D2 no 7']);
        $this->say('alamatnya pindah ke blok D2 no 7 kak');
        $this->assertSame('Siap kak, admin cek dulu ya 🙏', $this->lastBot());
        $this->ai->will(['intent' => 'cancel']);
        $this->say('gak jadi deh kak, batal aja');
        $this->assertSame('pending', $order->fresh()->status); // the admin decides
        $this->assertCount(3, $this->alerts('intake_change'));
        $this->assertCount($sent + 3, $this->bot());
        $this->assertSame('completed', $this->intake()->status);
    }

    public function test_after_the_order_status_questions_are_answered_from_the_order_without_the_model(): void
    {
        [$merchant, $owner] = $this->shop();
        $order = $this->orderPlaced($owner);
        $calls = count($this->ai->calls);

        $this->say('kak pesanan saya sampai mana ya?');
        $this->assertSame('Pesanannya masih diproses ya kak, nanti kami kabari saat driver sudah berangkat 😊', $this->lastBot());

        app(OrderService::class)->transition($order, 'assigned', $owner, ['driver_id' => $this->driverFor($merchant)->id]);
        $this->say('udah sampe mana kak?'); // the tracking link, as the auto-reply sends it
        $link = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->sole();
        $this->assertStringContainsString('/track/' . $order->fresh()->tracking_token, $link->body);
        $this->assertSame($order->id, $link->order_id);
        $this->say('kurirnya dimana kak?'); // the link went out minutes ago: not again
        $this->assertSame('Pesanannya sedang dalam pengantaran ya kak, mohon ditunggu 😊', $this->lastBot());
        $this->assertCount(1, WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'auto_reply')->get());

        app(OrderService::class)->transition($order->fresh(), 'in_progress', $owner);
        app(OrderService::class)->transition($order->fresh(), 'delivered', $owner);
        $this->say('sudah sampai belum ya kak?');
        $this->assertStringContainsString("Pesanan {$order->order_number} sudah diantar pukul", $this->lastBot());
        $this->assertSame($calls, count($this->ai->calls)); // rules only
        $sent = count($this->bot());
        $this->say('kak telurnya kok ada yg pecah'); // after delivery only status questions: the admin answers the rest
        $this->assertCount($sent, $this->bot());
        $this->assertNotNull($this->conversation()->fresh()->unanswered_since);

        $this->travel(7)->hours();
        $this->say('sudah sampai belum ya kak?'); // the order is long finished: the bot is done with it
        $this->assertCount($sent, $this->bot());
    }

    public function test_after_the_order_thanks_and_acknowledgements_get_no_reply_and_no_alert(): void
    {
        [, $owner] = $this->shop();
        $this->orderPlaced($owner);
        [$sent, $calls, $alerts] = [count($this->bot()), count($this->ai->calls), AdminAlert::withoutGlobalScopes()->count()];
        foreach (['baik kak', 'oke', 'makasih', 'siap kak ditunggu 🙏'] as $text) {
            $this->say($text);
        }
        $this->assertSame([$sent, $calls, $alerts], [count($this->bot()), count($this->ai->calls), AdminAlert::withoutGlobalScopes()->count()]);
        $this->assertNull($this->conversation()->fresh()->unanswered_since);
    }

    public function test_after_the_order_a_question_the_bot_cannot_answer_gets_no_reply_and_the_bot_keeps_answering(): void
    {
        [, $owner] = $this->shop();
        $this->orderPlaced($owner);
        $sent = count($this->bot());
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('kak bisa minta nota pembelian?');
        $this->assertCount($sent, $this->bot()); // no "belum bisa jawab"
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);
        $this->assertSame(1, $this->intake()->followup_handovers);

        $this->say('pesanan saya kapan dikirim kak?'); // later messages: the bot still answers
        $this->assertStringContainsString('masih diproses', $this->lastBot());
        $this->assertNull($this->intake()->followup_paused_at);
        $this->assertNotNull($this->conversation()->fresh()->unanswered_since); // the question still waits for the admin
    }

    public function test_more_than_three_hand_overs_for_one_order_pause_the_bot_until_resumed(): void
    {
        [, $owner] = $this->shop();
        $this->orderPlaced($owner);
        foreach (['tambah gas 1 lagi kak', 'galonnya jadi 3 ya', 'besok aja kirimnya', 'bisa minta nota?'] as $k => $text) {
            $this->ai->will($k < 3 ? $this->items(['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => 1]) : ['intent' => 'question', 'shop_must_answer' => true]);
            $this->say($text);
        }
        $intake = $this->intake();
        $this->assertSame([4, 'auto_pause'], [$intake->followup_handovers, $intake->followup_pause_reason]);
        $this->assertNotNull($intake->followup_paused_at);
        $this->assertNotContains(IntakeReplies::DEFAULT_CANNOT_ANSWER, $this->bot());
        $paused = AdminAlert::withoutGlobalScopes()->where('channel', 'in_app')->where('title', 'Bot dijeda otomatis')->sole();
        $this->assertStringContainsString('Bot dijeda otomatis, mohon cek percakapan', $paused->body);
        $this->assertStringContainsString('/chat-orders?intake=' . $intake->ulid, $paused->url);

        // Paused: the bot says nothing, the admin sees the waiting message
        $sent = count($this->bot());
        $this->say('kak pesanan saya sampai mana?');
        $this->assertCount($sent, $this->bot());
        $this->assertNotNull($this->conversation()->fresh()->unanswered_since);
        $row = collect($this->actingAs($owner)->getJson('/api/v1/whatsapp/intakes')->assertOk()->json('data.intakes'))->firstWhere('id', $intake->ulid);
        $this->assertSame([true, true, 'auto_pause'], [$row['can_resume'], $row['followup']['paused'], $row['followup']['pause_reason']]);

        // Resume: works after an order too, and reads the waiting question
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/resume")->assertOk();
        $this->assertStringContainsString('masih diproses', $this->lastBot());
        $this->assertSame([null, 0], [$this->intake()->followup_paused_at, $this->intake()->followup_handovers]);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$intake->ulid}/resume")->assertStatus(422); // not paused any more
    }

    public function test_after_the_order_an_admin_reply_answers_what_came_before_and_the_bot_answers_the_next_message(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->orderPlaced($owner);
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_reply_delay_min' => 120, 'intake_reply_delay_max' => 120]);
        $sent = count($this->bot());

        $this->say('oke kak, kira2 jam berapa sampai?');
        $this->appReply('Sekitar jam 2 kak'); // the admin answered it before the bot did
        $this->worker(3 * 60);
        $this->assertCount($sent, $this->bot()); // never answered twice
        $this->assertNull($this->conversation()->fresh()->unanswered_since);

        $this->say('kak sampai mana ya?'); // straight after: no quiet window
        $this->worker(3 * 60);
        $this->assertCount($sent + 1, $this->bot());
        $this->assertStringContainsString('masih diproses', $this->lastBot());
    }

    public function test_after_the_order_the_model_is_used_at_most_the_merchants_limit(): void
    {
        [$merchant, $owner] = $this->shop();
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_followup_ai_cap' => 2]);
        $this->orderPlaced($owner);
        $calls = count($this->ai->calls);
        foreach (['tambah gas 1 kak', 'galonnya 3 aja'] as $text) {
            $this->ai->will($this->items(['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => 1]));
            $this->say($text);
        }
        $sent = count($this->bot());
        $this->say('kak bisa dikirim pakai kardus?'); // over the limit: to the admin without the model, no reply
        $this->assertSame($calls + 2, count($this->ai->calls));
        $this->assertCount($sent, $this->bot());
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);
        $this->say('sampai mana kak?'); // rules still answer
        $this->assertStringContainsString('masih diproses', $this->lastBot());
        $this->assertSame(2, $this->intake()->followup_ai_calls);
    }

    public function test_resume_also_ends_an_older_change_request_pause(): void
    {
        [, $owner] = $this->shop();
        $order = $this->orderPlaced($owner);
        $legacy = WaIntake::create([ // as made before after-order mode
            'ulid' => (string) Str::ulid(), 'merchant_id' => $order->merchant_id, 'wa_account_id' => $this->intake()->wa_account_id,
            'wa_conversation_id' => $this->conversation()->id, 'order_id' => $order->id, 'wa_id' => self::CUSTOMER, 'status' => 'handed_over',
            'started_by' => 'order_change', 'handover_reason' => 'order_change', 'salutation' => 'kak', 'items' => [], 'retries' => [],
            'last_processed_message_id' => WaMessage::withoutGlobalScope(MerchantScope::class)->max('id'),
        ]);
        $sent = count($this->bot());
        $this->say('kak sampai mana?');
        $this->assertCount($sent, $this->bot()); // still paused

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$legacy->ulid}/resume")->assertOk();
        $this->assertSame('cancelled', $legacy->fresh()->status);
        $this->assertStringContainsString('masih diproses', $this->lastBot()); // the waiting question, answered
    }

    public function test_the_assigned_notification_answers_a_waiting_status_question_only(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        [$merchant, $owner] = $this->shop(['unanswered_alert_enabled' => true, 'unanswered_minutes' => 10]);
        $order = $this->orderFor($merchant, ['customer_phone' => '0812-0000-1234']); // an order made in Hontal, no chat order
        $this->say('kak pesanan saya sampai mana?');
        $this->assertNotNull($this->conversation()->unanswered_since);
        $this->assertNotNull($this->actingAs($owner)->getJson('/api/v1/whatsapp/chats')->json('data.chats.0.waiting_since'));

        app(OrderService::class)->transition($order, 'assigned', $owner, ['driver_id' => $this->driverFor($merchant)->id]);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
        $this->assertTrue(WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'assigned')->where('status', 'sent')->exists());
        $this->assertNull($this->conversation()->fresh()->unanswered_since);
        $this->assertNull($this->actingAs($owner)->getJson('/api/v1/whatsapp/chats')->json('data.chats.0.waiting_since'));

        // Another question is not answered by the notification
        $other = $this->orderFor($merchant, ['customer_phone' => '0812-0000-1234']);
        $this->say('kak bisa minta nota?');
        app(OrderService::class)->transition($other, 'assigned', $owner, ['driver_id' => $this->driverFor($merchant)->id]);
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
        $this->assertNotNull($this->conversation()->fresh()->unanswered_since);
        $this->assertNotNull($this->actingAs($owner)->getJson('/api/v1/whatsapp/chats')->json('data.chats.0.waiting_since'));
    }

    public function test_a_change_while_the_transfer_is_being_checked_goes_to_the_admin(): void
    {
        [, $owner] = $this->shop(['intake_transfer_enabled' => true, 'intake_bank_details' => 'BCA 1']);
        $this->toSummary($owner);
        $this->tap('pay:transfer');
        $this->tap('confirm:yes');
        $this->photo();
        $calls = count($this->ai->calls);
        $this->say('eh tambah gas 1 lagi ya kak');
        $this->assertSame($calls, count($this->ai->calls));
        $this->assertSame(['handed_over', 'order_change'], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertSame(IntakeReplies::DEFAULT_CHANGE_REPLY, $this->lastBot());
        $this->assertStringContainsString('"eh tambah gas 1 lagi ya kak"', $this->alerts('intake_change')->first()->body);
    }

    public function test_the_driver_sees_the_address_details(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->toSummary($owner);
        $this->say('ya');
        $order = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->findOrFail($this->intake()->order_id);
        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $merchant->id]);
        $driver = $this->driverFor($merchant, ['user_id' => $driverUser->id]);
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'route_date' => today(), 'total_stops' => 1]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);
        RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'order_id' => $order->id, 'stop_sequence' => 1]);

        $stop = $this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertOk()->json('data.stops.0.order');
        $this->assertSame('Jl. Contoh No. 1, Ujungberung, Bandung', $stop['delivery_address']);
        $this->assertSame('Detail alamat: Blok C7 No. 4, pagar hijau · Pesanan via WhatsApp.', $stop['delivery_notes']);
        $this->assertSame('Pesanan via WhatsApp.', $order->fresh()->delivery_notes); // stored apart
    }

    public function test_silence_times_are_per_merchant(): void
    {
        [, $owner] = $this->shop(['intake_remind_minutes' => 5, 'intake_expire_minutes' => 12]);
        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->later(6);
        $this->assertStringContainsString('pesanannya mau dilanjut?', $this->lastBot());
        $this->later(7);
        $this->assertSame('expired', $this->intake()->status);
        $this->assertStringContainsString('tidak membalas 12 menit', $this->alerts('intake_expired')->first()->body);
    }

    public function test_cash_orders_show_in_the_cashier_report_and_both_tables_leave_out_cancelled_and_failed(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->toSummary($owner);
        $this->say('ya');
        DeliveryOrder::factory()->create(['merchant_id' => $merchant->id, 'cashier_name' => 'Chat WhatsApp', 'status' => 'cancelled',
            'product_name' => 'x', 'order_value' => 99000, 'payment_method' => 'cash']);
        $today = now()->format('Y-m-d');

        $cashier = $this->actingAs($owner)->getJson("/api/v1/reports/cashier-summary?start_date={$today}&end_date={$today}")->assertOk()->json('data');
        $this->assertSame([['Chat WhatsApp', 62000.0, 1]], array_map(fn ($r) => [$r['cashier_name'], (float) $r['total_cash'], $r['total_orders']], $cashier['rows']));
        $this->assertSame(1, $cashier['excluded_orders']);
        $this->assertSame(['cancelled', 'failed'], $cashier['excluded_statuses']);

        $products = $this->actingAs($owner)->getJson("/api/v1/reports/product-summary?start_date={$today}&end_date={$today}")->assertOk()->json('data');
        $this->assertSame([['Aqua Galon 19L', 'galon', 2, 40000], ['Gas Elpiji 3 kg', 'tabung', 1, 22000]], // from the stored lines, exact
            array_map(fn ($r) => [$r['product'], $r['unit'], (int) $r['quantity'], (int) $r['value']], $products['rows']));
        $this->assertSame(0, $products['unsplit']['orders']);
    }

    public function test_chat_orders_shows_tapped_buttons_photos_and_the_last_messages_with_the_waiting_time(): void
    {
        [, $owner] = $this->shop(['intake_transfer_enabled' => true, 'intake_bank_details' => 'BCA 1']);
        $this->toSummary($owner);
        $this->tap('pay:transfer', 'Transfer bank');
        $this->tap('confirm:yes', 'Ya, pesan');
        $this->photo();
        $intake = $this->intake();

        $messages = collect($this->actingAs($owner)->getJson("/api/v1/whatsapp/intakes/{$intake->ulid}")->assertOk()->json('data.messages'));
        $this->assertContains('Ya, pesan', $messages->where('direction', 'inbound')->pluck('body'));
        $this->assertNotContains('[interactive]', $messages->pluck('body'));
        $photo = $messages->firstWhere('type', 'image');
        $this->assertSame(['📷 Foto', true], [$photo['body'], $photo['has_media']]);
        $this->assertNotNull($messages->firstWhere('type', 'location')['location']);
        $this->assertSame('JPEG-BYTES', $this->actingAs($owner)->get("/api/v1/whatsapp/messages/{$photo['id']}/media")->assertOk()->streamedContent());

        $this->travel(7)->minutes();
        $this->say2('halo kak, mau tanya ongkir');
        $chats = collect($this->actingAs($owner)->getJson('/api/v1/whatsapp/chats')->assertOk()->json('data.chats'));
        $waiting = $chats->firstWhere('phone', '0812-0000-5678');
        $this->assertSame(['halo kak, mau tanya ongkir'], array_column($waiting['messages'], 'body'));
        $this->assertNotNull($waiting['waiting_since']);
        $ours = $chats->firstWhere('phone', '0812-0000-1234');
        $this->assertCount(3, $ours['messages']); // the last few, newest last
        $this->assertSame(['📷 Foto'], array_values(array_column(array_filter($ours['messages'], fn ($m) => $m['direction'] === 'inbound'), 'body')));
        $this->assertNull($ours['waiting_since']); // the bot answered

        [, $other] = $this->shop([], '2222', 'secret-b');
        $this->actingAs($other)->get("/api/v1/whatsapp/messages/{$photo['id']}/media")->assertNotFound();
    }

    public function test_a_changed_unanswered_time_applies_to_customers_already_waiting(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['auto_reply_enabled' => false, 'unanswered_minutes' => 10]);
        $this->say('halo kak mau pesan');
        $this->later(1);
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['unanswered_minutes' => 5])->assertOk();
        $this->later(3);
        $this->assertCount(0, $this->alerts('unanswered'));
        $this->later(2); // 5 minutes after the message
        $this->assertCount(1, $this->alerts('unanswered'));

        // Raised while waiting: the alert comes at the new time, not never
        $this->say2('kak?');
        $this->actingAs($owner)->putJson('/api/v1/whatsapp/settings', ['unanswered_minutes' => 20])->assertOk();
        $this->later(6);
        $this->assertCount(1, $this->alerts('unanswered'));
        $this->later(15);
        $this->assertCount(2, $this->alerts('unanswered'));
    }

    // ── Fixes after the 8 Dec live test ──

    /** The customer deletes one of their messages */
    private function revoke(?string $wamid = null): void
    {
        $wamid ??= WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'inbound')->latest('id')->value('wamid');
        $this->incoming(['type' => 'revoke', 'revoke' => ['original_message_id' => $wamid]]);
    }

    private function chats(User $user): array
    {
        return $this->actingAs($user)->getJson('/api/v1/whatsapp/chats')->assertOk()->json('data.chats.0');
    }

    public function test_an_opener_after_old_unanswered_change_requests_gets_the_greeting_and_the_model_never_sees_the_old_chat(): void
    {
        [, $owner] = $this->shop();
        $this->toSummary($owner);
        $this->say('ya'); // order created, not delivered yet
        $this->ai->will(['intent' => 'order', 'delivery_date' => '2026-12-08'] + $this->items(['catalogue_id' => null, 'text' => 'telur', 'quantity' => 1]));
        $this->say('kalau belum diantar besok aja, telurnya tambah 1kg'); // a change request, alerted; the admin never answered
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 3]));
        $this->say('Kak, besok bisa kirim 3 galon?');
        $this->assertCount(2, $this->alerts('intake_change'));
        $calls = count($this->ai->calls);

        $this->travel(1)->day();
        $this->say('Halo kak mau pesan bisa?'); // an opener is not a change request: a new chat order, at once
        $this->assertCount(2, $this->alerts('intake_change'));
        $this->assertSame(['followup', 'collecting', 'Halo kak 😊 Mau pesan apa kak?'], [$this->intake()->started_by, $this->intake()->status, $this->lastBot()]);
        $this->assertSame($calls, count($this->ai->calls)); // no model for an opener
        $this->assertCount(0, $this->alerts('intake_handover'));

        // The next reading sees only this chat order: the opener and the greeting
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2');
        $this->assertSame([['from' => 'customer', 'text' => 'Halo kak mau pesan bisa?'], ['from' => 'shop', 'text' => 'Halo kak 😊 Mau pesan apa kak?']],
            last($this->ai->calls)['history']);
        $this->assertStringContainsString('Diantar ke alamat biasa ya kak?', $this->lastBot()); // a returning customer now
    }

    public function test_an_unsure_question_goes_on_with_the_order_and_only_a_clear_one_hands_over_without_the_greeting(): void
    {
        [, $owner] = $this->shop();
        // Read as a question, but not one only the shop can answer: the bot asks what to order
        $this->say('Halo kak sy Rina, mau pesan bisa? 🙏');
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => false]);
        $this->startOrder($owner);
        $this->assertSame(['collecting', ['Halo kak 😊 Mau pesan apa kak?']], [$this->intake()->status, $this->bot()]);

        // Even "shop must answer", when it is really an opener ("mau pesan bisa?"), never hands over
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('kak bisa pesan sekarang?');
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertSame('Mau pesan apa kak? Tulis nama barang dan jumlahnya ya 😊', $this->lastBot());

        // A clear question for the shop: no reply at all (not even the greeting); the admins are reminded
        $this->appReply('#stop');
        $this->travel(1)->minute();
        $this->say('ada promo minggu ini kak?');
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $sent = count($this->bot());
        $this->startOrder($owner);
        $this->assertSame('collecting', $this->intake()->status);
        $this->assertCount($sent, $this->bot());
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);
        $this->assertCount(0, $this->alerts('intake_handover'));
    }

    public function test_deleted_messages_are_never_read_answered_or_counted_as_questions(): void
    {
        [, $owner] = $this->shop(['unanswered_minutes' => 5]);
        $this->revoke('wamid.GONE'); // a deleted message alone: nothing to answer
        $this->assertNull($this->conversation()->unanswered_since);
        $chat = $this->chats($owner);
        $this->assertSame([['Pesan dihapus pelanggan', true]], array_map(fn ($m) => [$m['body'], $m['deleted']], $chat['messages']));
        $this->assertNull($chat['waiting_since']);

        $this->say('Halo kak mau pesan');
        $this->revoke(); // deletes it…
        $this->say('Halo kak mau pesan'); // …and writes it again
        $this->startOrder($owner);
        $this->assertSame(['Halo kak 😊 Mau pesan apa kak?'], $this->bot());
        $this->assertSame([], $this->ai->calls);

        $this->revoke(); // inside the chat order: no answer, no model
        $this->assertCount(1, $this->bot());
        $this->assertSame([], $this->ai->calls);

        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2 ya');
        // The deleted message, the deletions and the deleted copy are not in the model's context
        $this->assertSame([['from' => 'shop', 'text' => 'Halo kak 😊 Mau pesan apa kak?']], $this->ai->calls[0]['history']);
        $this->assertSame(['galon 2 ya'], $this->ai->calls[0]['messages']);
    }

    public function test_resume_reads_what_the_customer_wrote_while_paused_then_every_new_message(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak mau ngobrol sama admin aja');
        $this->ai->will(['intent' => 'other', 'wants_human' => true]);
        $this->startOrder($owner);
        $this->assertSame('handed_over', $this->intake()->status);
        $this->say('Halo kak mau pesan'); // while paused: the bot stays quiet
        $this->assertCount(1, $this->bot());

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$this->intake()->ulid}/resume")->assertOk();
        $this->assertSame('Mau pesan apa kak? Tulis nama barang dan jumlahnya ya 😊', $this->lastBot()); // answered the waiting message
        $this->assertCount(1, $this->ai->calls); // an opener: no model

        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2');
        $this->assertSame(['galon 2'], last($this->ai->calls)['messages']);
        $this->assertStringContainsString('kirim lokasi', $this->lastBot());
    }

    public function test_resume_skips_what_the_admin_answered_and_otherwise_asks_the_current_question_again(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak mau ngobrol sama admin aja');
        $this->ai->will(['intent' => 'other', 'wants_human' => true]);
        $this->startOrder($owner);
        $this->say('galon 3 dong kalau gitu');
        $this->appReply('Galon Rp 20.000 kak'); // the admin answered from the WhatsApp app
        $calls = count($this->ai->calls);

        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$this->intake()->ulid}/resume")->assertOk();
        $this->assertSame($calls, count($this->ai->calls)); // already answered by the admin: not read again
        $this->assertSame('Mau pesan apa kak? Tulis nama barang dan jumlahnya ya 😊', $this->lastBot()); // the current question again
        $this->assertSame('items', $this->intake()->pending_question);
    }

    public function test_a_bot_message_that_fails_at_meta_is_retried_from_the_queue(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo kak mau pesan');
        $this->graphFailures = 1; // the greeting meets #131000 once
        $this->startOrder($owner);
        $greeting = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'intake_bot')->sole();
        $this->assertSame(['queued', '131000', 1], [$greeting->status, $greeting->error_code, $greeting->attempts]); // not failed

        $this->worker(31);
        $this->assertSame(['sent', 2], [$greeting->fresh()->status, $greeting->fresh()->attempts]);
    }

    public function test_mark_handled_clears_the_waiting_time_and_the_bot_never_reads_what_came_before(): void
    {
        [$merchant, $owner] = $this->shop();
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->say('kak galon 2 ya');
        $this->assertNotNull($this->chats($dispatcher)['waiting_since']);

        $this->actingAs($dispatcher)->postJson("/api/v1/whatsapp/chats/{$this->conversation()->id}/handled")->assertNoContent();
        $chat = $this->chats($dispatcher);
        $this->assertNull($chat['waiting_since']);
        $this->assertNotNull($chat['handled_at']);

        $this->travel(2)->minutes();
        $this->say('halo kak mau pesan');
        $this->assertNotNull($this->chats($dispatcher)['waiting_since']); // a new message waits again
        $this->startOrder($dispatcher);
        $this->assertSame(['Halo kak 😊 Mau pesan apa kak?'], $this->bot()); // "galon 2" came before "Mark handled": not read
        $this->ai->will($this->items(['catalogue_id' => $this->gas, 'text' => 'gas', 'quantity' => 1]));
        $this->say('gas 1');
        $this->assertSame(['halo kak mau pesan', 'Halo kak 😊 Mau pesan apa kak?'], array_column($this->ai->calls[0]['history'], 'text'));

        // Other merchants' chats cannot be marked
        [, $other] = $this->merchantWithWhatsApp([], '2222', 'secret-b');
        $this->actingAs($other)->postJson("/api/v1/whatsapp/chats/{$this->conversation()->id}/handled")->assertNotFound();
    }

    public function test_after_24_hours_a_waiting_chat_shows_the_window_as_closed(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak galon 2 ya');
        $this->assertTrue($this->chats($owner)['window_open']);
        $this->travel(25)->hours();
        $chat = $this->chats($owner);
        $this->assertFalse($chat['window_open']); // shown as "tidak dibalas (lewat 24 jam)"
        $this->assertNotNull($chat['waiting_since']);
    }

    public function test_a_customer_opener_with_keywords_on_starts_the_bot_without_the_model(): void
    {
        [$merchant] = $this->shop();
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_keywords_enabled' => true]);
        $this->say('Halo kak mau pesan bisa?');
        $this->assertSame(['keyword', 'collecting'], [$this->intake()->started_by, $this->intake()->status]);
        $this->assertSame([], $this->ai->calls);
        $this->assertSame(['Halo kak 😊 Mau pesan apa kak?'], $this->bot());
    }

    public function test_a_handed_over_chat_replaced_by_a_new_order_keeps_the_customers_newer_messages(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak mau ngobrol sama admin aja');
        $this->ai->will(['intent' => 'other', 'wants_human' => true]);
        $this->startOrder($owner);
        $this->say('ya udah galon 2 aja kak'); // while handed over
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->startOrder($owner); // a new chat order replaces the paused one
        $this->assertSame(['ya udah galon 2 aja kak'], last($this->ai->calls)['messages']);
        $this->assertStringContainsString('kirim lokasi', $this->lastBot());
    }

    /** The customer's latest message */
    private function lastInbound(): WaMessage
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'inbound')->latest('id')->firstOrFail();
    }

    private function reminders(): \Illuminate\Support\Collection
    {
        return AdminAlert::withoutGlobalScopes()->where('kind', 'intake_question')->where('channel', 'in_app')->orderBy('id')->pluck('title');
    }

    public function test_a_message_the_bot_cannot_answer_reminds_the_admins_after_5_and_30_minutes(): void
    {
        [, $owner] = $this->shop();
        $this->say('halo kak mau pesan');
        $this->startOrder($owner);
        $this->photo(); // a photo without words: once broke the bot (a reply text that no longer existed)
        $this->assertCount(1, $this->bot());
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);

        $this->worker(4 * 60);
        $this->assertCount(0, $this->reminders());
        $this->worker(61);
        $this->assertSame(['Pesan pelanggan belum dibalas (5 menit)'], $this->reminders()->all());
        $this->assertStringContainsString('/chat-orders?intake=' . $this->intake()->ulid,
            AdminAlert::withoutGlobalScopes()->where('kind', 'intake_question')->latest('id')->value('url'));
        $this->worker(25 * 60);
        $this->assertSame(['Pesan pelanggan belum dibalas (5 menit)', 'Pesan pelanggan belum dibalas (30 menit)'], $this->reminders()->all());
        $this->worker(60 * 60);
        $this->assertCount(2, $this->reminders()); // two layers only
    }

    public function test_an_admin_answer_or_mark_handled_stops_the_reminders(): void
    {
        [, $owner] = $this->shop();
        $this->say('kak bisa kirim ke luar kota?');
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->startOrder($owner);
        $this->worker(6 * 60);
        $this->assertCount(1, $this->reminders());
        $this->appReply('Bisa kak, ongkirnya beda ya'); // the admin answers
        $this->assertNotNull($this->lastInbound()->resolved_at);
        $this->worker(30 * 60);
        $this->assertCount(1, $this->reminders());

        // Another chat: "Mark handled" before the first reminder
        $this->say2('kak kok bot sih jawabnya');
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->where('wa_id', '6281200005678')->firstOrFail();
        app(\App\Services\WhatsApp\UnknownMessageReminders::class)->schedule(WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)->latest('id')->first());
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/chats/{$conversation->id}/handled")->assertNoContent();
        $this->worker(40 * 60);
        $this->assertCount(1, $this->reminders());
    }

    public function test_product_questions_are_answered_from_the_catalogue(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->say('halo kak mau pesan');
        $this->startOrder($owner);
        $calls = count($this->ai->calls);

        $this->say('kak ada barang apa saja?');
        $this->assertSame("Produk yang tersedia ya kak 😊\n• Aqua Galon 19L (galon) — Rp 20.000\n• Gas Elpiji 3 kg (tabung) — Rp 22.000\n\nMau pesan yang mana kak? Tulis nama barang dan jumlahnya ya 😊",
            $this->lastBot());
        $this->say('harga galon berapa kak?');
        $this->assertSame("Harganya ya kak 😊\n• Aqua Galon 19L (galon) — Rp 20.000\n\nMau pesan yang mana kak? Tulis nama barang dan jumlahnya ya 😊", $this->lastBot());
        $this->say('gas ready?');
        $this->assertStringStartsWith("Stoknya ya kak 😊\n• Gas Elpiji 3 kg (tabung): ready — Rp 22.000", $this->lastBot());
        $this->assertSame($calls, count($this->ai->calls)); // no model
        $this->assertSame('items', $this->intake()->pending_question);

        // Where inventory is kept: ready or habis, without numbers unless the merchant shows them
        app(\App\Services\FeatureManager::class)->enable($merchant, 'inventory');
        DB::table('products')->where('merchant_id', $merchant->id)->where('name', 'Aqua Galon 19L')->update(['stock_qty' => 7]);
        $this->say('stok galon masih ada?');
        $this->assertStringStartsWith("Stoknya ya kak 😊\n• Aqua Galon 19L (galon): ready — Rp 20.000", $this->lastBot());
        $this->say('gas ready?');
        $this->assertStringStartsWith("Stoknya ya kak 😊\n• Gas Elpiji 3 kg (tabung): habis", $this->lastBot());
        $this->say('kak ada barang apa saja?');
        $this->assertStringContainsString("• Aqua Galon 19L (galon) — Rp 20.000\n• Gas Elpiji 3 kg (tabung) — Rp 22.000 (habis)", $this->lastBot());

        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_show_stock' => true]);
        $this->say('stok galon masih ada?');
        $this->assertStringStartsWith("Stoknya ya kak 😊\n• Aqua Galon 19L (galon): stok 7 galon — Rp 20.000", $this->lastBot());
        $this->say('kak ada barang apa saja?');
        $this->assertStringContainsString("• Aqua Galon 19L (galon) — Rp 20.000 (stok 7)", $this->lastBot());

        // Not a product of the shop: not answered from the catalogue
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $sent = count($this->bot());
        $this->say('harga beras berapa kak?');
        $this->assertCount($sent, $this->bot());
        $this->assertSame($calls + 1, count($this->ai->calls));
    }

    public function test_a_product_question_without_a_chat_order_is_answered_and_starts_one(): void
    {
        [$merchant] = $this->shop();
        $this->say('kak yang ready produk apa aja?');
        $intake = $this->intake();
        $this->assertSame(['catalogue', 'collecting', 'items'], [$intake->started_by, $intake->status, $intake->pending_question]);
        $this->assertStringStartsWith("Halo kak 😊\n\nProduk yang tersedia ya kak 😊\n• Aqua Galon 19L (galon) — Rp 20.000", $this->lastBot());
        $this->assertSame([], $this->ai->calls);
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->say('galon 1 ya');
        $this->assertStringContainsString('Mau dikirim ke alamat mana kak?', $this->lastBot());

        // The bot off: nothing
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_enabled' => false]);
        $sent = count($this->bot());
        $this->say2('kak ada barang apa saja?');
        $this->assertCount($sent, $this->bot());
    }

    public function test_after_the_order_a_product_question_is_answered_from_the_catalogue(): void
    {
        [, $owner] = $this->shop();
        $this->orderPlaced($owner);
        $calls = count($this->ai->calls);
        $this->say('kak harga gas berapa ya sekarang?');
        $this->assertSame("Harganya ya kak 😊\n• Gas Elpiji 3 kg (tabung) — Rp 22.000", $this->lastBot());
        $this->assertSame([$calls, 0], [count($this->ai->calls), $this->intake()->followup_handovers]);
    }

    public function test_every_paused_or_stuck_chat_order_can_be_resumed_or_closed(): void
    {
        [, $owner] = $this->shop();
        $order = $this->orderPlaced($owner);
        $completed = $this->intake();
        // A change request from before after-order mode (as stuck on the live system: no button worked)
        $legacy = WaIntake::create([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $order->merchant_id, 'wa_account_id' => $completed->wa_account_id,
            'wa_conversation_id' => $this->conversation()->id, 'order_id' => $order->id, 'wa_id' => self::CUSTOMER, 'status' => 'handed_over',
            'started_by' => 'order_change', 'handover_reason' => 'order_change', 'salutation' => 'kak', 'items' => [], 'retries' => [],
            'last_processed_message_id' => WaMessage::withoutGlobalScope(MerchantScope::class)->max('id'),
        ]);
        $row = $this->actingAs($owner)->getJson("/api/v1/whatsapp/intakes/{$legacy->ulid}")->assertOk()->json('data');
        $this->assertSame([true, true], [$row['can_resume'], $row['can_cancel']]);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$legacy->ulid}/cancel")->assertOk();
        $this->assertSame('cancelled', $legacy->fresh()->status);

        // The follow-up after the order: "Stop following up", and back with "Resume bot"
        $row = $this->actingAs($owner)->getJson("/api/v1/whatsapp/intakes/{$completed->ulid}")->assertOk()->json('data');
        $this->assertSame([true, false], [$row['can_close_followup'], $row['can_cancel']]);
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$completed->ulid}/close-followup")->assertOk()
            ->assertJsonPath('data.followup.pause_reason', 'admin_closed')->assertJsonPath('data.can_resume', true);
        $this->assertNotContains($completed->ulid, array_column($this->actingAs($owner)->getJson('/api/v1/whatsapp/intakes')->json('data.intakes'), 'id'));
        $sent = count($this->bot());
        $this->say('kak sampai mana?');
        $this->assertCount($sent, $this->bot()); // the bot no longer answers about this order
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$completed->ulid}/resume")->assertOk();
        $this->assertStringContainsString('masih diproses', $this->lastBot());
    }

    /** A second customer number (another chat) */
    private function say2(string $text): void
    {
        $message = ['from' => '6281200005678', 'id' => 'wamid.IN' . uniqid('', true), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]];
        $this->webhook('messages', ['contacts' => [['wa_id' => '6281200005678', 'profile' => ['name' => 'Dewi']]], 'messages' => [$message]]);
    }

    /** The cron's queue worker after some seconds (delayed answers on the database queue) */
    private function worker(int $seconds): void
    {
        $this->travel($seconds)->seconds();
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
    }

    // ── The owner's chatbot texts (Hontal shows the page and approves every change) ──

    private function hontal(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
    }

    /** Hontal shows the page for the merchant; returns the Hontal admin */
    private function chatbotPage(Merchant $merchant): User
    {
        $admin = $this->hontal();
        $this->actingAs($admin)->postJson("/api/v1/admin/chatbot/merchants/{$merchant->id}/visibility", ['visible' => true, 'reason' => 'requested by owner'])->assertOk();
        return $admin;
    }

    /** Every change waiting is approved by Hontal */
    private function approveAll(User $admin): void
    {
        foreach ($this->actingAs($admin)->getJson('/api/v1/admin/chatbot/pending')->assertOk()->json('data') as $change) {
            $this->actingAs($admin)->postJson("/api/v1/admin/chatbot/{$change['id']}/approve")->assertOk();
        }
    }

    private function question(User $owner, array $data): void
    {
        $this->actingAs($owner)->postJson('/api/v1/chatbot/questions', $data)->assertCreated();
    }

    public function test_the_chatbot_page_is_hidden_until_hontal_shows_it_and_is_only_for_the_owner(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->actingAs($owner)->getJson('/api/v1/chatbot')->assertForbidden();
        $this->assertFalse($this->actingAs($owner)->getJson('/api/v1/features')->json('data.chatbot_replies'));

        $admin = $this->chatbotPage($merchant);
        $this->assertTrue($this->actingAs($owner)->getJson('/api/v1/features')->json('data.chatbot_replies'));
        $page = $this->actingAs($owner)->getJson('/api/v1/chatbot')->assertOk()->json('data');
        $this->assertCount(count(\App\Services\Intake\ChatbotTexts::KEYS), $page['texts']);
        $this->assertSame([], $page['questions']);
        $this->assertSame('requested by owner', DB::table('merchant_admin_events')->where('setting', 'chatbot_replies')->value('reason'));

        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->actingAs($dispatcher)->getJson('/api/v1/chatbot')->assertForbidden(); // the owner's page
        $this->actingAs($owner)->getJson('/api/v1/admin/chatbot/pending')->assertForbidden(); // Hontal only

        // Another merchant sees nothing of this one's texts
        $this->question($owner, ['title' => 'Jam buka', 'phrases' => ['jam buka'], 'reply' => 'Buka 07.00 kak']);
        [$merchantB, $ownerB] = $this->shop([], '2222', 'secret-b');
        $this->chatbotPage($merchantB);
        $this->assertSame([], $this->actingAs($ownerB)->getJson('/api/v1/chatbot')->json('data.questions'));
        $id = $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions.0.id');
        $this->actingAs($ownerB)->putJson("/api/v1/chatbot/questions/{$id}", ['title' => 'Jam buka', 'phrases' => ['jam buka'], 'reply' => 'Buka 08.00'])->assertNotFound();

        // Hidden again: no page (texts already approved stay in use)
        $this->actingAs($admin)->postJson("/api/v1/admin/chatbot/merchants/{$merchant->id}/visibility", ['visible' => false])->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/chatbot')->assertForbidden();
    }

    public function test_an_owners_text_waits_for_hontals_approval_then_the_bot_uses_it(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);

        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/greeting', ['text' => 'Halo kak {nama} 😊'])->assertStatus(422); // unknown placeholder
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/confirm_shared', ['text' => 'Lokasinya benar kak?'])->assertStatus(422); // {alamat} must stay
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/greeting', ['text' => 'Selamat datang di {toko} kak 🙏 Mau pesan apa?'])->assertOk()
            ->assertJsonPath('data.pending', 1);

        // Waiting: the bot still says the old text
        $this->say('halo');
        $this->startOrder($owner);
        $this->assertSame(IntakeReplies::DEFAULT_GREETING, $this->lastBot());

        $change = $this->actingAs($admin)->getJson('/api/v1/admin/chatbot/pending')->json('data.0');
        $this->assertSame([IntakeReplies::DEFAULT_GREETING, 'Selamat datang di {toko} kak 🙏 Mau pesan apa?'], [$change['current']['reply'], $change['proposed']['reply']]);
        $this->actingAs($admin)->postJson("/api/v1/admin/chatbot/{$change['id']}/approve")->assertOk();
        $this->assertCount(1, AdminAlert::withoutGlobalScopes()->where('kind', 'chatbot_review')->where('channel', 'in_app')->get());

        $this->appReply('#stop');
        $this->travel(1)->minute();
        $this->say('halo lagi');
        $this->startOrder($owner);
        $this->assertSame('Selamat datang di Toko Segar kak 🙏 Mau pesan apa?', $this->lastBot()); // in use at once

        // Back to the default, also replacing an older setting from Settings → WhatsApp
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_change_reply' => 'Siap kak 🙏']);
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/change_received', ['text' => ''])->assertOk()->assertJsonPath('data.pending', 1);
        $this->approveAll($admin);
        $this->assertNull(\App\Models\TenantWaSetting::forMerchant($merchant->id)->fresh()->intake_change_reply);
        $text = collect($this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.texts'))->firstWhere('key', 'change_received');
        $this->assertSame([IntakeReplies::DEFAULT_CHANGE_REPLY, false], [$text['current'], $text['customised']]);
    }

    public function test_a_rejected_change_keeps_the_live_text_and_shows_hontals_note(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->question($owner, ['title' => 'COD', 'phrases' => ['bisa cod', 'bayar di tempat'], 'reply' => 'Bisa kak, bayar di tempat ya 😊']);
        $this->approveAll($admin);

        $id = $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions.0.id');
        $this->actingAs($owner)->putJson("/api/v1/chatbot/questions/{$id}", ['title' => 'COD', 'phrases' => ['bisa cod'], 'reply' => 'Bisa banget, transfer juga boleh'])->assertOk();
        $change = $this->actingAs($admin)->getJson('/api/v1/admin/chatbot/pending')->json('data.0');
        $this->actingAs($admin)->postJson("/api/v1/admin/chatbot/{$change['id']}/reject", ['note' => 'Transfer belum aktif untuk toko ini'])->assertOk();

        $q = $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions.0');
        $this->assertSame(['Bisa kak, bayar di tempat ya 😊', true, null], [$q['reply'], $q['is_live'], $q['pending']]);
        $this->assertSame(['rejected', 'Transfer belum aktif untuk toko ini', 'Bisa banget, transfer juga boleh'],
            [$q['review']['decision'], $q['review']['note'], $q['review']['proposal']['reply']]);
        $this->assertStringContainsString('Transfer belum aktif', AdminAlert::withoutGlobalScopes()->where('kind', 'chatbot_review')->latest('id')->value('body'));
    }

    public function test_an_owners_question_is_answered_by_the_bot_once_approved(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->question($owner, ['title' => 'Jam buka', 'phrases' => ['jam buka', 'buka jam berapa', 'tutup jam berapa'], 'reply' => 'Kami buka setiap hari 07.00–17.00 kak 😊']);
        $this->question($owner, ['title' => 'Ongkir', 'phrases' => ['ongkos kirim', 'ongkir'], 'reply' => 'Gratis ongkir untuk area {toko} kak']);
        $this->question($owner, ['title' => 'COD', 'phrases' => ['bisa cod'], 'reply' => 'Bisa COD kak']);
        $this->actingAs($owner)->postJson('/api/v1/chatbot/test', ['text' => 'kak jam buka sampai jam berapa?'])->assertOk()
            ->assertJsonPath('data.now', null)->assertJsonPath('data.after_approval.title', 'Jam buka');

        $this->say('halo kak');
        $this->startOrder($owner);
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->say('jam bukanya sampai jam berapa kak?');
        $this->assertCount(1, $this->ai->calls); // not approved yet: the model read it, the admin answers
        $this->assertCount(1, $this->bot());

        $this->approveAll($admin);
        $this->say('kak jam buka sampai jam berapa?');
        $this->assertCount(1, $this->ai->calls); // the owner's question: no model
        $this->assertSame('Kami buka setiap hari 07.00–17.00 kak 😊', $this->bot()[1]);
        $this->assertStringContainsString('Mau pesan apa', $this->lastBot()); // and its own question again
        $this->say('ongkos krim brp kak?'); // a typo in a longer word is forgiven
        $this->assertContains('Gratis ongkir untuk area Toko Segar kak', $this->bot());

        // An order with a question in it is read by the model
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('galon 2 ya kak, bisa cod?');
        $this->assertCount(2, $this->ai->calls);
        $this->assertNotContains('Bisa COD kak', $this->bot());
        $this->assertSame(2.0, (float) $this->intake()->items[0]['quantity']);

        // "Bu": the owner's "kak" follows the customer's wish
        $this->intake()->update(['salutation' => 'bu']);
        $this->say('ongkirnya berapa?');
        $this->assertSame('Gratis ongkir untuk area Toko Segar Bu', array_values(array_filter($this->bot(), fn ($b) => str_starts_with($b, 'Gratis')))[1]);
    }

    public function test_a_question_without_a_chat_order_is_answered_without_pushing_an_order(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->question($owner, ['title' => 'Jam buka', 'phrases' => ['jam buka'], 'reply' => 'Kami buka 07.00–17.00 kak 😊']);
        $this->approveAll($admin);

        $this->say('permisi kak, jam buka toko sampai jam berapa ya?');
        $this->assertSame(["Halo kak 😊\n\nKami buka 07.00–17.00 kak 😊"], $this->bot()); // only the answer
        $this->assertSame('question', $this->intake()->started_by);
        $this->assertSame([], $this->ai->calls);

        $this->later(70);
        $this->assertCount(1, $this->bot()); // no "pesanannya mau dilanjut?"
        $this->later(300);
        $this->assertSame('expired', $this->intake()->status);
        $this->assertCount(0, $this->alerts('intake_expired')); // nothing to tell the admin

        // Asked again later: answered again, and an order after it is taken by the bot
        $this->say('kak jam buka?');
        $this->assertCount(2, $this->bot());
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->say('mau pesan galon 2');
        $this->assertStringContainsString('Mau dikirim ke alamat mana', $this->lastBot());
    }

    public function test_deleting_a_live_question_waits_for_hontal_and_an_unapproved_one_goes_at_once(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->question($owner, ['title' => 'Jam buka', 'phrases' => ['jam buka'], 'reply' => 'Buka 07.00 kak']);
        $this->approveAll($admin);
        $this->question($owner, ['title' => 'Promo', 'phrases' => ['ada promo'], 'reply' => 'Belum ada promo kak']);
        $this->actingAs($owner)->postJson('/api/v1/chatbot/questions', ['title' => 'x', 'phrases' => ['kak'], 'reply' => 'y'])->assertStatus(422); // too vague

        [$live, $draft] = $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions');
        $this->actingAs($owner)->deleteJson("/api/v1/chatbot/questions/{$draft['id']}")->assertOk();
        $this->actingAs($owner)->deleteJson("/api/v1/chatbot/questions/{$live['id']}")->assertOk();
        $questions = $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions');
        $this->assertCount(1, $questions); // the draft is gone; the live one waits
        $this->assertSame('delete', $questions[0]['pending']['action']);

        $this->say('jam buka kak?'); // still answered until Hontal approves
        $this->assertSame(["Halo kak 😊\n\nBuka 07.00 kak"], $this->bot());
        $this->approveAll($admin);
        $this->assertSame([], $this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions'));
    }

    // ── The order form for a first-time customer, and starting by itself ──

    public function test_a_first_time_customer_gets_the_order_form_and_one_reply_fills_the_order(): void
    {
        [$merchant, $owner] = $this->shop();
        $this->textSwitch($merchant, 'order_form', true);
        $this->geocodes['Jl. Mawar No. 12, depan masjid'] = ['formatted_address' => 'Jl. Mawar No.12, Ujungberung, Bandung', 'place_id' => 'm12',
            'geometry' => ['location' => ['lat' => -6.913, 'lng' => 107.697], 'location_type' => 'ROOFTOP'], 'types' => ['street_address']];
        $this->say('halo kak mau pesan');
        $this->startOrder($owner);
        $form = $this->lastBot();
        $this->assertStringStartsWith('Baik kak, untuk pemesanan mohon bantu dilengkapi', $form); // no "Mau pesan apa"
        $this->assertStringContainsString("Nama:\nProduk dan jumlah:\nAlamat:", $form);
        $this->assertSame([], $this->ai->calls);

        // The customer copies the form: its hints are not read as their words
        $this->ai->will(['intent' => 'order', 'customer_name' => 'Rina', 'address_text' => 'Jl. Mawar No. 12, depan masjid', 'notes' => 'taruh di teras',
            'items' => [['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2, 'unit' => null, 'action' => 'add']]]);
        $this->say("Nama: Rina\nProduk dan jumlah: galon 2\nAlamat: (tulis juga patokannya jika ada) Jl. Mawar No. 12, depan masjid\nSpecial request: (dikirim besok / disimpan di atas meja / extra kerupuk, dll) taruh di teras");
        $read = $this->ai->calls[0]['messages'][0];
        $this->assertStringNotContainsString('dikirim besok', $read);
        $this->assertStringNotContainsString('patokannya', $read);
        $this->assertStringContainsString('form', $this->ai->calls[0]['asked']);
        $this->assertCount(1, $this->ai->calls); // the whole order in one reading

        // Then as usual: the prices, the pin to confirm, the summary
        $this->assertStringContainsString('Titik di peta di atas sudah sesuai', $this->lastBot());
        $this->assertStringContainsString('Rp 40.000', implode("\n", $this->bot()));
        $this->tap('loc:yes');
        $intake = $this->intake();
        $this->assertSame(['Rina', 'taruh di teras', 'awaiting_confirmation'], [$intake->customer_name, $intake->notes, $intake->status]);
        $this->assertStringContainsString('Ringkasan pesanan', $this->lastBot()); // no name or address asked one by one
    }

    public function test_the_order_form_is_only_for_new_customers_who_want_to_order_and_only_when_switched_on(): void
    {
        [$merchant, $owner] = $this->shop(['intake_auto_start_minutes' => 5]);
        $this->textSwitch($merchant, 'order_form', true);
        Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'customer_name' => 'Bu Sari', 'phone' => '081200001234',
            'default_address' => 'Jl. Mawar 3', 'default_latitude' => -6.912, 'default_longitude' => 107.695]);
        $this->say('halo kak mau pesan');
        $this->startOrder($owner);
        $this->assertSame(IntakeReplies::DEFAULT_GREETING, $this->lastBot()); // a known customer: the usual questions

        // A new customer who only greets: the usual greeting; the form once they say they want to order
        $this->say2('pagi kak');
        $this->travel(6)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--memory' => 0]); // no memory stop: a long test run passes 128 MB
        $chatB = WaIntake::withoutGlobalScope(MerchantScope::class)->where('wa_id', '6281200005678')->latest('id')->firstOrFail();
        $botB = fn () => WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_intake_id', $chatB->id)->where('event', 'intake_bot')->orderBy('id')->pluck('body')->all();
        $this->assertSame([IntakeReplies::DEFAULT_GREETING], $botB());
        $this->say2('mau pesan kak');
        $this->assertStringStartsWith('Baik kak, untuk pemesanan', last($botB()));
        $this->say2('mau pesan kak');
        $this->assertStringNotContainsString('untuk pemesanan mohon', last($botB())); // the form once per chat order
    }

    public function test_the_bot_starts_by_itself_when_nobody_takes_up_an_order_message(): void
    {
        $this->shop(['intake_auto_start_minutes' => 5]);
        $this->say('kak mau pesan');
        $this->later(4);
        $this->assertSame([], $this->bot()); // the admin still has time
        $this->later(2);
        $this->assertSame('auto', $this->intake()->started_by);
        $this->assertSame([IntakeReplies::DEFAULT_GREETING], $this->bot());
        $this->assertSame([], $this->ai->calls); // an opener needs no model
    }

    public function test_the_bot_does_not_start_by_itself_after_an_admin_reply_or_for_a_complaint(): void
    {
        $this->shop(['intake_auto_start_minutes' => 5]);
        $this->say('kak mau pesan');
        $this->appReply('Iya kak, mau pesan apa?'); // the admin took it up
        $this->later(6);
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count());

        $this->say('kak telur kemarin pecah 2, gimana ya?');
        $this->ai->will(['intent' => 'question', 'shop_must_answer' => true]);
        $this->later(6);
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count()); // a complaint stays with the admin
        $this->assertCount(1, $this->ai->calls);

        // Two messages: only the latest one's turn counts, and the model reads both
        $this->say('kak');
        $this->later(2);
        $this->ai->will(['intent' => 'order']);
        $this->say('bisa antar galon hari ini?');
        $this->later(4); // 6 minutes after "kak": its turn has passed (a later message came)
        $this->assertSame(0, WaIntake::withoutGlobalScope(MerchantScope::class)->count());
        $this->later(2);
        $this->assertSame('auto', $this->intake()->started_by);
    }

    public function test_hontal_approves_several_changes_at_once_and_the_owner_hears_it_once(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->question($owner, ['title' => 'Jam buka', 'phrases' => ['jam buka'], 'reply' => 'Buka 07.00 kak']);
        $this->question($owner, ['title' => 'COD', 'phrases' => ['bisa cod'], 'reply' => 'Bisa COD kak']);
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/ask_name', ['text' => 'Boleh tahu atas nama siapa kak?'])->assertOk();
        $ids = collect($this->actingAs($admin)->getJson('/api/v1/admin/chatbot/pending')->json('data'))->pluck('id');

        $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/approve', ['ids' => $ids->take(2)->all()])->assertOk()->assertJsonCount(1, 'data');
        $alerts = AdminAlert::withoutGlobalScopes()->where('kind', 'chatbot_review')->where('channel', 'in_app')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame('2 perubahan teks chatbot disetujui', $alerts->first()->title);
        $this->assertCount(2, collect($this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.questions'))->where('is_live', true));
        $this->actingAs($owner)->postJson('/api/v1/admin/chatbot/approve', ['ids' => $ids->all()])->assertForbidden(); // Hontal only
    }

    public function test_stop_following_up_does_not_keep_the_bot_from_starting_a_new_chat_order(): void
    {
        [$merchant, $owner] = $this->shop();
        $order = $this->orderPlaced($owner); // still pending
        $completed = $this->intake();
        $this->actingAs($owner)->postJson("/api/v1/whatsapp/intakes/{$completed->ulid}/close-followup")->assertOk();
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_auto_start_minutes' => 5]);
        $sent = count($this->bot());

        $this->travel(1)->minute(); // the next day's greeting, after "Stop following up" (which also marks the chat handled)
        $this->say('Pagi kak');
        $this->later(6);
        $intake = $this->intake();
        $this->assertSame(['auto', 'collecting'], [$intake->started_by, $intake->status]); // a new chat order
        $this->assertNotSame($completed->id, $intake->id);
        $this->assertCount($sent + 1, $this->bot());
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_stop_after_the_order_keeps_the_bot_out_while_the_order_is_under_way(): void
    {
        [$merchant, $owner] = $this->shop();
        $order = $this->orderPlaced($owner);
        $this->appReply('baik kak, saya bantu ya #stop'); // after the order: the bot pauses in this chat
        $this->assertSame('admin_stop', $this->intake()->followup_pause_reason);
        \App\Models\TenantWaSetting::forMerchant($merchant->id)->update(['intake_auto_start_minutes' => 5]);
        $chatOrders = WaIntake::withoutGlobalScope(MerchantScope::class)->count();

        $this->say('Pagi kak');
        $this->later(6);
        $this->assertSame($chatOrders, WaIntake::withoutGlobalScope(MerchantScope::class)->count()); // the admin is dealing with it

        $order->update(['status' => 'delivered', 'delivered_at' => now()->subDay()]); // the order is finished
        $this->say('Sore kak');
        $this->later(6);
        $this->assertSame('auto', $this->intake()->started_by);
    }

    // ── Standard texts switched on or off per merchant (owner asks, Hontal approves) ──

    /** A text switched on or off as if Hontal had approved it */
    private function textSwitch(Merchant $merchant, string $key, bool $on): void
    {
        \App\Models\ChatbotReply::withoutGlobalScopes()->updateOrCreate(
            ['merchant_id' => $merchant->id, 'kind' => 'standard', 'text_key' => $key], ['enabled' => $on]);
        \App\Services\Intake\ChatbotTexts::forget($merchant->id);
    }

    public function test_an_owner_switches_texts_off_and_on_with_hontals_approval(): void
    {
        [$merchant, $owner] = $this->shop();
        $admin = $this->chatbotPage($merchant);
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/ask_location/switch', ['enabled' => false])->assertStatus(422); // needed for the order
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/reminder/switch', ['enabled' => false])->assertOk()->assertJsonPath('data.pending', 1);
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/reminder', ['text' => 'Kak, lanjut?'])->assertStatus(422); // one change at a time
        $text = collect($this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.texts'))->firstWhere('key', 'reminder');
        $this->assertSame([true, true, 'disable'], [$text['optional'], $text['enabled'], $text['pending']['action']]); // still on until approved
        $form = collect($this->actingAs($owner)->getJson('/api/v1/chatbot')->json('data.texts'))->firstWhere('key', 'order_form');
        $this->assertSame([true, false], [$form['optional'], $form['enabled']]); // the order form is off unless switched on

        $change = $this->actingAs($admin)->getJson('/api/v1/admin/chatbot/pending')->json('data.0');
        $this->assertStringStartsWith('Dimatikan', $change['proposed']['reply']);
        $this->approveAll($admin);

        // No "mau dilanjut?" any more
        $this->say('pesan galon');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 1]));
        $this->startOrder($owner);
        $this->later(70);
        $this->assertSame(0, substr_count(implode("\n", $this->bot()), 'mau dilanjut'));

        // Switching back on goes the same way
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/reminder/switch', ['enabled' => true])->assertOk()->assertJsonPath('data.pending', 1);
        $this->actingAs($owner)->putJson('/api/v1/chatbot/texts/reminder/switch', ['enabled' => false])->assertOk()->assertJsonPath('data.pending', 0); // withdrawn
    }

    public function test_switched_off_texts_are_not_sent_and_their_messages_wait_for_the_admin(): void
    {
        [$merchant, $owner] = $this->shop();
        foreach (['hello', 'voice_note', 'handover'] as $key) {
            $this->textSwitch($merchant, $key, false);
        }
        $this->say('galon 2 ya kak');
        $this->ai->will($this->items(['catalogue_id' => $this->galon, 'text' => 'galon', 'quantity' => 2]));
        $this->startOrder($owner);
        $this->assertStringStartsNotWith('Halo kak', $this->lastBot()); // no opener in front of the first answer
        $this->assertStringContainsString('Mau dikirim ke alamat mana', $this->lastBot());
        $sent = count($this->bot());

        $this->incoming(['type' => 'audio', 'audio' => ['id' => 'media-1', 'mime_type' => 'audio/ogg']]);
        $this->assertCount($sent, $this->bot()); // no "belum bisa membaca pesan suara"
        $this->assertSame(WaMessage::BOT_UNKNOWN, $this->lastInbound()->attention_reason);

        $this->ai->will(['intent' => 'other', 'wants_human' => true]);
        $this->say('mau sama admin aja');
        $this->assertSame(['handed_over', 'customer_asked'], [$this->intake()->status, $this->intake()->handover_reason]);
        $this->assertCount($sent, $this->bot()); // handed over without "admin kami yang lanjut bantu"
        $this->assertCount(1, $this->alerts('intake_handover'));
    }
}
