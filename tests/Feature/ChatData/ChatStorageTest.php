<?php

namespace Tests\Feature\ChatData;

use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\ChatData\ChatExporter;
use App\Services\ChatData\ChatText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/** Every message type is stored with its full content, with every bot and notification switch OFF */
class ChatStorageTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const CUSTOMER = '6281211112222';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        Storage::fake('local');
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'lookaside.example')) {
                return Http::response('FILEBYTES-' . basename(parse_url($r->url(), PHP_URL_PATH)), 200, ['Content-Type' => 'image/jpeg']);
            }
            if (preg_match('#/(media-[a-z0-9]+)$#', parse_url($r->url(), PHP_URL_PATH), $m)) {
                $mime = str_contains($m[1], 'audio') ? 'audio/ogg; codecs=opus' : (str_contains($m[1], 'doc') ? 'application/pdf' : 'image/jpeg');
                return Http::response(['url' => "https://lookaside.example/{$m[1]}", 'mime_type' => $mime, 'id' => $m[1]]);
            }
            return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT']]]);
        });
    }

    private function deliver(string $field, array $value): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [['field' => $field,
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111', 'display_phone_number' => '6285100000001']] + $value]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function inbound(string $id, string $type, array $content, array $extra = []): array
    {
        return ['from' => self::CUSTOMER, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => $type, $type => $content] + $extra;
    }

    public function test_every_inbound_type_is_stored_with_full_content_while_everything_is_off(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['enabled' => false, 'notify_assigned' => false, 'notify_arriving' => false,
            'notify_delivered' => false, 'notify_failed' => false]);
        $settings = TenantWaSetting::forMerchant($merchant->id);
        $this->assertFalse($settings->enabled);
        $this->assertFalse((bool) $settings->intake_enabled);
        $this->assertFalse((bool) $settings->auto_reply_enabled);

        $messages = [
            $this->inbound('wamid.T1', 'text', ['body' => 'Halo kak, mau pesan telur 2 kg']),
            $this->inbound('wamid.I1', 'image', ['id' => 'media-img1', 'mime_type' => 'image/jpeg', 'caption' => 'Ini bukti transfer']),
            $this->inbound('wamid.A1', 'audio', ['id' => 'media-audio1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]),
            $this->inbound('wamid.V1', 'video', ['id' => 'media-vid1', 'mime_type' => 'video/mp4']),
            $this->inbound('wamid.D1', 'document', ['id' => 'media-doc1', 'filename' => 'daftar-pesanan.pdf', 'mime_type' => 'application/pdf']),
            $this->inbound('wamid.S1', 'sticker', ['id' => 'media-stk1', 'mime_type' => 'image/webp']),
            $this->inbound('wamid.L1', 'location', ['latitude' => -6.9175, 'longitude' => 107.6191, 'name' => 'Rumah', 'address' => 'Jl. Dago 1']),
            ['from' => self::CUSTOMER, 'id' => 'wamid.C1', 'timestamp' => (string) now()->timestamp, 'type' => 'contacts',
             'contacts' => [['name' => ['formatted_name' => 'Pak Budi'], 'phones' => [['phone' => '+62 812-3333-4444']]]]],
            $this->inbound('wamid.B1', 'interactive', ['type' => 'button_reply', 'button_reply' => ['id' => 'yes', 'title' => 'Ya, benar']]),
            $this->inbound('wamid.LS1', 'interactive', ['type' => 'list_reply', 'list_reply' => ['id' => 'p1', 'title' => 'Telur Omega', 'description' => '1 kg']]),
            $this->inbound('wamid.BT1', 'button', ['payload' => 'STOP', 'text' => 'Berhenti']),
            $this->inbound('wamid.R1', 'reaction', ['message_id' => 'wamid.T1', 'emoji' => '👍']),
            $this->inbound('wamid.E1', 'edit', ['original_message_id' => 'wamid.T1', 'message' => ['type' => 'text', 'text' => ['body' => 'mau pesan telur 3 kg']]]),
            $this->inbound('wamid.X1', 'revoke', ['original_message_id' => 'wamid.T1']),
            ['from' => self::CUSTOMER, 'id' => 'wamid.U1', 'timestamp' => (string) now()->timestamp, 'type' => 'unsupported', 'errors' => [['code' => 131051, 'title' => 'Message type unknown']]],
        ];
        $this->deliver('messages', ['contacts' => [['wa_id' => self::CUSTOMER, 'profile' => ['name' => 'Sari']]], 'messages' => $messages]);

        $stored = WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'inbound')->get()->keyBy('wamid');
        $this->assertCount(count($messages), $stored);
        $text = fn (string $id) => ChatExporter::text($stored[$id]);
        $this->assertSame('Halo kak, mau pesan telur 2 kg', $text('wamid.T1'));
        $this->assertSame('[foto] Ini bukti transfer', $text('wamid.I1'));
        $this->assertSame('[pesan suara]', $text('wamid.A1'));
        $this->assertSame('[dokumen] daftar-pesanan.pdf', $text('wamid.D1'));
        $this->assertSame('[lokasi] Rumah, Jl. Dago 1 (-6.9175, 107.6191)', $text('wamid.L1'));
        $this->assertSame('[kontak] Pak Budi +62 812-3333-4444', $text('wamid.C1'));
        $this->assertSame('Ya, benar', $text('wamid.B1'));
        $this->assertSame('Telur Omega — 1 kg', $text('wamid.LS1'));
        $this->assertSame('Berhenti', $text('wamid.BT1'));
        $this->assertSame('[reaksi] 👍', $text('wamid.R1'));
        $this->assertSame('[diedit] mau pesan telur 3 kg', $text('wamid.E1'));
        $this->assertSame('[pesan dihapus]', $text('wamid.X1'));
        $this->assertSame('[tidak didukung] Message type unknown', $text('wamid.U1'));

        // Media kept on our disk at once (Meta's links expire), including the voice note
        foreach (['wamid.I1' => 'jpg', 'wamid.A1' => 'ogg', 'wamid.V1' => 'jpg', 'wamid.D1' => 'pdf', 'wamid.S1' => 'jpg'] as $id => $ext) {
            $m = $stored[$id]->fresh();
            $this->assertSame('stored', $m->media_status, $id);
            $this->assertStringEndsWith(".{$ext}", $m->media_path);
            Storage::disk('local')->assertExists($m->media_path);
        }
        // Nothing was sent to the customer
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/messages'));
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'outbound')->count());
    }

    public function test_a_customer_without_a_phone_number_is_stored_and_never_answered(): void
    {
        $this->merchantWithWhatsApp(['intake_enabled' => true, 'auto_reply_enabled' => true]);
        $this->deliver('messages', [
            'contacts' => [['user_id' => 'ID.1234567890123456789', 'profile' => ['name' => 'Dewi', 'username' => 'dewi.id']]],
            'messages' => [['from_user_id' => 'ID.1234567890123456789', 'id' => 'wamid.P1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'pesanan saya dimana kak?']]],
        ]);
        $m = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', 'wamid.P1')->sole();
        $this->assertSame('ID.1234567890123456789', $m->user_id);
        $this->assertSame(32, strlen($m->wa_id));
        $this->assertStringStartsWith('u', $m->wa_id); // a key, never a number anyone could message
        $c = WaConversation::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame(['Dewi', 'ID.1234567890123456789'], [$c->profile_name, $c->user_id]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/messages'));
    }

    public function test_replies_from_the_whatsapp_business_app_are_stored_with_text_and_media(): void
    {
        $this->merchantWithWhatsApp();
        $this->deliver('smb_message_echoes', ['message_echoes' => [
            ['from' => '6285100000001', 'to' => self::CUSTOMER, 'id' => 'wamid.EC1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Siap kak, dikirim jam 3 ya']],
            ['from' => '6285100000001', 'to' => self::CUSTOMER, 'id' => 'wamid.EC2', 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => 'media-img2', 'caption' => 'Ini katalognya']],
            ['from' => '6285100000001', 'to_user_id' => 'ID.999', 'id' => 'wamid.EC3', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Halo kak']],
        ]]);
        $echoes = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'app_reply')->get()->keyBy('wamid');
        $this->assertCount(3, $echoes);
        $this->assertSame('Siap kak, dikirim jam 3 ya', ChatExporter::text($echoes['wamid.EC1']));
        $this->assertSame('admin_app', ChatExporter::role($echoes['wamid.EC1']));
        $this->assertSame('[foto] Ini katalognya', ChatExporter::text($echoes['wamid.EC2']));
        $this->assertSame('stored', $echoes['wamid.EC2']->fresh()->media_status);
        $this->assertSame('ID.999', $echoes['wamid.EC3']->user_id);
    }

    public function test_media_stops_at_the_merchants_limit(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        \App\Models\WaDataSetting::create(['merchant_id' => $merchant->id, 'media_limit_mb' => 0]);
        $this->deliver('messages', ['messages' => [$this->inbound('wamid.I9', 'image', ['id' => 'media-img9'])]]);
        $this->assertSame('over_limit', WaMessage::withoutGlobalScope(MerchantScope::class)->where('wamid', 'wamid.I9')->value('media_status'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_large_export_has_every_message_once_grouped_by_conversation(): void
    {
        [$merchant, , $account] = $this->merchantWithWhatsApp();
        $conversations = collect(['6281200000001', '6281200000002'])->map(fn ($wa) => WaConversation::withoutGlobalScope(MerchantScope::class)
            ->create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => $wa]));
        $rows = [];
        for ($i = 0; $i < 600; $i++) { // interleaved: the two chats alternate
            $c = $conversations[$i % 2];
            $rows[] = ['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $c->id, 'direction' => 'inbound',
                'type' => 'text', 'wa_id' => $c->wa_id, 'wamid' => "wamid.B{$i}", 'body' => "pesan {$i}", 'status' => 'received',
                'created_at' => now()->subMinutes(600 - $i), 'updated_at' => now()];
        }
        WaMessage::insert($rows);

        $export = iterator_to_array(app(ChatExporter::class)->rows($merchant->id, now()->subDay(), now(), ['live'], false), false);
        $this->assertCount(600, $export);
        $this->assertCount(600, array_unique(array_column($export, 'text')));
        // All of the first chat, then all of the second, each in order
        $this->assertSame(array_fill(0, 300, 'live-' . $conversations[0]->id), array_column(array_slice($export, 0, 300), 'conversation_id'));
        $this->assertSame(['pesan 0', 'pesan 2', 'pesan 598', 'pesan 1'], [$export[0]['text'], $export[1]['text'], $export[299]['text'], $export[300]['text']]);
    }

    public function test_chat_text_for_outbound_rows_is_the_rendered_body(): void
    {
        $this->assertSame('Halo kak Sari, pesanan dikirim', ChatText::describe('template', ['messaging_product' => 'whatsapp', 'type' => 'template'], 'Halo kak Sari, pesanan dikirim'));
    }
}
