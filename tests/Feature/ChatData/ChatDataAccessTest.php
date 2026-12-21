<?php

namespace Tests\Feature\ChatData;

use App\Models\Merchant;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaDataAudit;
use App\Models\WaDataSetting;
use App\Models\WaHistoryMessage;
use App\Models\WaImportBatch;
use App\Models\WaImportedMessage;
use App\Models\WaMessage;
use App\Services\ChatData\ChatAnonymizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/** Import, export, anonymization, consent, access, audit, isolation, retention and delete-all */
class ChatDataAccessTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
    }

    /** A merchant with a short live chat (customer, bot, template, app reply) */
    private function shopWithChat(string $phoneNumberId = '1111', string $customer = '6281211112222', string $name = 'Sari Wulandari'): array
    {
        [$merchant, $owner, $account] = $this->merchantWithWhatsApp([], $phoneNumberId);
        $merchant->update(['company_name' => $phoneNumberId === '1111' ? 'TelurKu' : 'Toko Lain']);
        $c = WaConversation::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => $customer, 'profile_name' => $name]);
        $row = fn (array $a) => WaMessage::create($a + ['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $c->id, 'wa_id' => $customer]);
        $row(['direction' => 'inbound', 'type' => 'text', 'body' => "Kak saya Sari, kirim ke Jl. Merdeka No. 12 RT 03/RW 05 ya. HP 0812-1111-2222",
              'payload' => ['type' => 'text', 'text' => ['body' => "Kak saya Sari, kirim ke Jl. Merdeka No. 12 RT 03/RW 05 ya. HP 0812-1111-2222"]], 'status' => 'received']);
        $row(['direction' => 'outbound', 'event' => 'intake_bot', 'type' => 'text', 'body' => 'Baik kak Sari, pesanan dicatat 🙏', 'status' => 'sent']);
        $row(['direction' => 'inbound', 'type' => 'location', 'body' => '[location]', 'status' => 'received',
              'payload' => ['type' => 'location', 'location' => ['latitude' => -6.917512, 'longitude' => 107.619123]]]);
        $row(['direction' => 'outbound', 'event' => 'assigned', 'type' => 'template', 'body' => 'Halo kak Sari, pesanan ORD-20261203-0042 sedang dalam perjalanan', 'status' => 'delivered']);
        $row(['direction' => 'outbound', 'event' => 'app_reply', 'type' => 'text', 'body' => 'Transfer ke BCA 1234567890 a.n. TelurKu ya kak Sari', 'status' => 'sent',
              'payload' => ['type' => 'text', 'text' => ['body' => 'Transfer ke BCA 1234567890 a.n. TelurKu ya kak Sari']]]);
        return [$merchant, $owner, $account, $c];
    }

    private function consent(Merchant $merchant, bool $on = true): void
    {
        WaDataSetting::updateOrCreate(['merchant_id' => $merchant->id], ['training_consent' => $on]);
    }

    public function test_anonymization_examples_are_consistent_within_a_conversation(): void
    {
        $a = new ChatAnonymizer();
        $names = ['Sari Wulandari'];
        $examples = [
            'Kak saya Sari, kirim ke Jl. Merdeka No. 12 RT 03/RW 05 ya. HP 0812-1111-2222' => 'Kak saya [NAMA_1], kirim ke [ALAMAT_1] ya. HP [NO_HP_1]',
            'Ini nomor saya +62 812 1111 2222, kalau gak aktif ke 0857-9999-0000' => 'Ini nomor saya [NO_HP_1], kalau gak aktif ke [NO_HP_2]',
            'Transfer ke BCA 1234567890 a.n. Sari Wulandari' => 'Transfer ke BCA [REKENING_1] a.n. [NAMA_1]',
            'Lokasi: -6.917512, 107.619123 https://maps.app.goo.gl/AbCdEf123' => 'Lokasi: [LOKASI] [LOKASI]',
            'Atas nama Budi Santoso ya, Perum Griya Asri Blok C3' => 'Atas nama [NAMA_2] ya, [ALAMAT_2]',
            'Pesanan ORD-20261203-0042 sudah sampai, makasih Bu Wulandari' => 'Pesanan ORD-20261203-0042 sudah sampai, makasih Bu [NAMA_1]',
            'Harga Rp 65.000 per tray, total Rp 1.250.000' => 'Harga Rp 65.000 per tray, total Rp 1.250.000',
            'email saya sari@example.com' => 'email saya [EMAIL]',
        ];
        foreach ($examples as $in => $out) {
            $this->assertSame($out, $a->anonymize($in, 'live-1', $names), $in);
        }
        // Another conversation numbers its own values from 1
        $this->assertSame('HP [NO_HP_1]', $a->anonymize('HP 0857-9999-0000', 'live-2', []));
    }

    public function test_export_rows_roles_and_anonymized_sample(): void
    {
        [$merchant, $owner] = $this->shopWithChat();
        $admin = $this->admin();

        // Training export needs the merchant's consent
        $this->actingAs($admin)->postJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/export/preview", ['purpose' => 'training'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This merchant has not allowed Hontal to use its chats to improve its bot.']);
        $this->consent($merchant);

        $res = $this->actingAs($admin)->postJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/export/preview", ['purpose' => 'training', 'anonymize' => false])
            ->assertOk()->assertJsonPath('data.total', 5)->assertJsonPath('data.anonymized', true); // training is always anonymized
        $rows = collect($res->json('data.sample'));
        $this->assertSame(['customer', 'bot', 'customer', 'template', 'admin_app'], $rows->pluck('sender_role')->all());
        $this->assertSame('Kak saya [NAMA_1], kirim ke [ALAMAT_1] ya. HP [NO_HP_1]', $rows[0]['text']);
        $this->assertSame('Baik kak [NAMA_1], pesanan dicatat 🙏', $rows[1]['text']);
        $this->assertSame('[lokasi] dibagikan ([LOKASI])', $rows[2]['text']);
        $this->assertSame('Transfer ke BCA [REKENING_1] a.n. TelurKu ya kak [NAMA_1]', $rows[4]['text']);
        $this->assertStringStartsWith('live-', $rows[0]['conversation_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rows[0]['timestamp_wib']);
        $this->assertStringNotContainsString('6281211112222', $res->getContent());

        // CSV and JSON downloads are audited
        $csv = $this->actingAs($admin)->post("/api/v1/admin/chat-data/merchants/{$merchant->id}/export", ['purpose' => 'training', 'format' => 'csv']);
        $csv->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringContainsString('conversation_id,source,timestamp_wib,direction,sender_role,message_type,text,media_ref,order_id', $body);
        $this->assertStringContainsString('[NO_HP_1]', $body);
        $this->assertStringNotContainsString('0812-1111-2222', $body);
        $json = $this->actingAs($admin)->post("/api/v1/admin/chat-data/merchants/{$merchant->id}/export", ['purpose' => 'training', 'format' => 'json']);
        $this->assertCount(5, json_decode($json->streamedContent(), true));
        $audit = WaDataAudit::where('action', 'export')->latest('id')->first();
        $this->assertSame(['training', true, 'json', 5], [$audit->purpose, $audit->details['anonymized'], $audit->details['format'], $audit->details['rows']]);
        $this->assertSame($admin->id, $audit->user_id);

        // The owner's own copy may keep the real text
        $own = $this->actingAs($owner)->postJson('/api/v1/chat-data/export/preview', ['anonymize' => false])->assertOk();
        $this->assertSame('Kak saya Sari, kirim ke Jl. Merdeka No. 12 RT 03/RW 05 ya. HP 0812-1111-2222', $own->json('data.sample.0.text'));
    }

    public function test_access_control_and_tenant_isolation(): void
    {
        [$merchantA, $ownerA] = $this->shopWithChat('1111', '6281211112222', 'Sari');
        [$merchantB, $ownerB] = $this->shopWithChat('2222', '6281299998888', 'Rina');
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchantA->id]);

        $this->actingAs($dispatcher)->getJson('/api/v1/chat-data')->assertForbidden();
        $this->actingAs($dispatcher)->postJson('/api/v1/chat-data/export/preview', [])->assertForbidden();
        $this->actingAs($ownerA)->getJson("/api/v1/admin/chat-data/merchants/{$merchantB->id}")->assertForbidden();
        $this->actingAs($ownerA)->postJson("/api/v1/admin/chat-data/merchants/{$merchantB->id}/export/preview", ['purpose' => 'merchant_request'])->assertForbidden();

        // Each owner exports only their own chats
        $a = $this->actingAs($ownerA)->post('/api/v1/chat-data/export', ['anonymize' => false, 'format' => 'json'])->streamedContent();
        $this->assertStringContainsString('Sari', $a);
        $this->assertStringNotContainsString('Rina', $a);
        $this->assertSame(5, count(json_decode($a, true)));
        $this->assertSame($merchantA->id, WaDataAudit::where('action', 'export')->latest('id')->value('merchant_id'));
    }

    public function test_import_needs_consent_shows_a_preview_and_stays_apart_from_live_chats(): void
    {
        [$merchant] = $this->shopWithChat();
        $admin = $this->admin();
        $txt = "31/12/23 21.16 - Bu Ani: Kak mau pesan telur 2 kg, kirim ke Jl. Kenanga No. 5\n31/12/23 21.17 - TelurKu: Siap kak 🙏\n31/12/23 21.18 - Bu Ani: <Media tidak disertakan>\n";
        $file = UploadedFile::fake()->createWithContent('Chat WhatsApp dengan Bu Ani.txt', $txt);

        $this->actingAs($admin)->post("/api/v1/admin/chat-data/merchants/{$merchant->id}/import/preview", ['files' => [$file]], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->consent($merchant);
        $preview = $this->actingAs($admin)->post("/api/v1/admin/chat-data/merchants/{$merchant->id}/import/preview",
            ['files' => [UploadedFile::fake()->createWithContent('Chat WhatsApp dengan Bu Ani.txt', $txt)]], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame([3, ['TelurKu'], 'dmy'], [$preview->json('data.messages'), $preview->json('data.suggested_business'), $preview->json('data.date_order')]);
        $this->assertSame(0, WaImportedMessage::count()); // nothing saved by the preview

        $this->actingAs($admin)->postJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/import",
            ['token' => $preview->json('data.token'), 'business_senders' => ['TelurKu']])->assertCreated()
            ->assertJsonPath('data.counts.customer', 2)->assertJsonPath('data.counts.business', 1)->assertJsonPath('data.counts.media', 1);
        $this->assertSame(5, WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count()); // live chats untouched
        $this->assertSame('import', WaDataAudit::latest('id')->value('action'));

        // The imported dataset is exported as its own source
        $rows = collect($this->actingAs($admin)->postJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/export/preview",
            ['purpose' => 'training', 'sources' => ['imported'], 'from' => '2023-12-01', 'to' => '2024-01-31'])->json('data.sample'));
        $this->assertSame(['imported', 'customer', 'Kak mau pesan telur 2 kg, kirim ke [ALAMAT_1]'],
            [$rows[0]['source'], $rows[0]['sender_role'], $rows[0]['text']]);
        $this->assertSame('admin_app', $rows[1]['sender_role']);

        // Deleting the batch is audited
        $batch = WaImportBatch::sole();
        $this->actingAs($admin)->deleteJson("/api/v1/admin/chat-data/batches/{$batch->id}")->assertOk();
        $this->assertSame(0, WaImportedMessage::count());
        $this->assertSame('delete_batch', WaDataAudit::latest('id')->value('action'));
    }

    public function test_consent_and_retention_are_the_owners_and_hontals_switches_are_the_admins(): void
    {
        [$merchant, $owner] = $this->shopWithChat();
        $this->actingAs($owner)->getJson('/api/v1/chat-data')->assertOk()
            ->assertJsonPath('data.settings.training_consent', false)->assertJsonPath('data.settings.retention_months', 12)
            ->assertJsonPath('data.settings.shadow_mode', false)->assertJsonPath('data.settings.kb_live', false);
        $this->actingAs($owner)->putJson('/api/v1/chat-data/settings', ['training_consent' => true, 'retention_months' => 6])->assertOk()
            ->assertJsonPath('data.settings.training_consent', true)->assertJsonPath('data.settings.retention_months', 6);
        $this->assertNotNull(WaDataSetting::where('merchant_id', $merchant->id)->value('consent_changed_at'));
        $this->actingAs($owner)->putJson('/api/v1/chat-data/settings', ['retention_months' => 7])->assertStatus(422);
        // The owner cannot switch Hontal's tools; the admin can
        $this->actingAs($owner)->putJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/settings", ['shadow_mode' => true])->assertForbidden();
        $this->actingAs($this->admin())->putJson("/api/v1/admin/chat-data/merchants/{$merchant->id}/settings", ['shadow_mode' => true])->assertOk()
            ->assertJsonPath('data.settings.shadow_mode', true);
        $this->assertSame(['settings', 'settings'], WaDataAudit::orderBy('id')->pluck('action')->all()); // refused changes leave no trace
    }

    public function test_retention_prunes_old_chats_and_delete_all_needs_the_business_name(): void
    {
        Storage::fake('local');
        [$merchant, $owner, $account, $c] = $this->shopWithChat();
        [$other] = $this->shopWithChat('2222', '6281299998888', 'Rina');
        $old = WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->first();
        Storage::disk('local')->put("wa-media/{$merchant->id}/2025/01/{$old->id}.jpg", 'x');
        $old->forceFill(['created_at' => now()->subMonths(13), 'media_path' => "wa-media/{$merchant->id}/2025/01/{$old->id}.jpg", 'media_size' => 1])->saveQuietly();
        WaHistoryMessage::create(['merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'wa_id' => '6281211112222', 'wamid' => 'wamid.H-old',
            'direction' => 'inbound', 'type' => 'text', 'body' => 'lama', 'sent_at' => now()->subMonths(14)]);

        $this->artisan('chats:prune', ['--merchant' => $merchant->id])->assertSuccessful();
        $this->assertSame(4, WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $this->assertSame(0, WaHistoryMessage::withoutGlobalScopes()->count());
        Storage::disk('local')->assertMissing("wa-media/{$merchant->id}/2025/01/{$old->id}.jpg");

        $this->actingAs($owner)->postJson('/api/v1/chat-data/delete-all', ['confirm' => 'wrong'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/chat-data/delete-all', ['confirm' => $merchant->company_name])->assertOk()
            ->assertJsonPath('deleted.messages', 4);
        $this->assertSame(0, WaMessage::withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());
        $this->assertNull($c->fresh()->profile_name);
        $this->assertSame(5, WaMessage::withoutGlobalScopes()->where('merchant_id', $other->id)->count()); // the other merchant keeps its chats
        $this->assertSame('delete_all', WaDataAudit::latest('id')->value('action'));
    }
}
