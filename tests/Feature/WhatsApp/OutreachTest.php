<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaMarketingConsent;
use App\Models\WaOutreachMessage;
use App\Models\WaOutreachPromo;
use App\Models\WaOutreachSetting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Follow-up & promo from the admins' own WhatsApp: the rules Hontal keeps, the app's copy, the customer's answer */
class OutreachTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private Merchant $merchant;
    private User $owner;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        Http::fake(['*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT']]])]);
        [$this->merchant, $this->owner] = $this->merchantWithWhatsApp(['enabled' => false]);
        $this->merchant->update(['company_name' => 'Toko Contoh', 'timezone' => 'Asia/Jakarta']);
        $this->customer = Customer::factory()->create(['merchant_id' => $this->merchant->id, 'customer_name' => 'Bu Sari', 'phone' => '081211110001']);
        $this->travelTo(Carbon::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
    }

    private function enable(): void
    {
        WaOutreachSetting::create(['merchant_id' => $this->merchant->id, 'enabled' => true]);
    }

    private function open(string $kind, ?int $promo = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->postJson('/api/v1/crm/outreach/open', ['customer_id' => $this->customer->id, 'kind' => $kind, 'promo_id' => $promo]);
    }

    private function webhook(string $field, array $value): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9999', 'changes' => [['field' => $field,
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111', 'display_phone_number' => '6285100000001']] + $value]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-a'),
        ], $raw)->assertOk();
    }

    private function customerSays(string $text, string $id): void
    {
        $this->webhook('messages', ['messages' => [['from' => '6281211110001', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    }

    public function test_off_by_default_and_staff_cannot_use_it_until_the_owner_switches_it_on(): void
    {
        $this->open('follow_up')->assertStatus(422)->assertJsonPath('message', 'Follow-up & promo is switched off (WhatsApp → Follow-up & promo).');
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($dispatcher)->getJson('/api/v1/crm/follow-ups')->assertForbidden();
        $this->actingAs($dispatcher)->getJson("/api/v1/crm/outreach/customers/{$this->customer->id}")->assertForbidden();
        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.wa_outreach', false);

        $this->actingAs($this->owner)->putJson('/api/v1/whatsapp/outreach', ['enabled' => true])->assertOk()->assertJsonPath('data.settings.enabled', true);
        $this->actingAs($dispatcher)->getJson('/api/v1/crm/follow-ups')->assertOk(); // the shop's admins send from the list
        $this->open('follow_up', null, $dispatcher)->assertCreated();
        $this->assertSame($dispatcher->id, WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->sole()->user_id);
        $this->actingAs($dispatcher)->putJson('/api/v1/whatsapp/outreach', ['enabled' => false])->assertForbidden(); // the switch is the owner's
    }

    public function test_a_follow_up_opens_the_chat_with_the_text_once_per_30_days_and_only_in_hours(): void
    {
        $this->enable();
        $res = $this->open('follow_up')->assertCreated();
        $text = 'Halo kak Bu Sari 😊 Pesanannya dari Toko Contoh sudah siap lagi nih. Mau dipesankan seperti biasa kak?';
        $this->assertSame($text, $res->json('data.text'));
        $this->assertSame('https://wa.me/6281211110001?text=' . rawurlencode($text), $res->json('data.link'));

        $this->open('follow_up')->assertStatus(422)->assertJsonPath('message', 'Already followed up in the last 30 days.');
        $this->travelTo(Carbon::parse('2027-01-24 10:30:00', 'Asia/Jakarta'));
        $this->open('follow_up')->assertCreated(); // a month later

        $this->travelTo(Carbon::parse('2027-03-01 20:15:00', 'Asia/Jakarta'));
        $this->open('follow_up')->assertStatus(422)->assertJsonPath('message', 'Only between 08:00 and 20:00.');
        $this->travelTo(Carbon::parse('2027-03-02 07:59:00', 'Asia/Jakarta'));
        $this->open('follow_up')->assertStatus(422);
    }

    public function test_promos_need_a_yes_first_then_one_per_month_and_never_the_same_twice(): void
    {
        $this->enable();
        $a = WaOutreachPromo::create(['merchant_id' => $this->merchant->id, 'name' => 'Promo Natal', 'body' => 'Kak {nama}, telur diskon 10% sampai 31 Des di {toko} 🎄']);
        $b = WaOutreachPromo::create(['merchant_id' => $this->merchant->id, 'name' => 'Promo Tahun Baru', 'body' => 'Promo tahun baru kak {nama}!']);

        $this->open('promo', $a->id)->assertStatus(422)->assertJsonPath('message', 'Ask first: the customer has not agreed to promos.');
        $this->open('opt_in')->assertCreated();
        $this->open('opt_in')->assertStatus(422); // asked: not again within 30 days

        // The admin's message comes back from the WhatsApp Business app: confirmed
        $asked = WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('kind', 'opt_in')->sole();
        $this->webhook('smb_message_echoes', ['message_echoes' => [['from' => '6285100000001', 'to' => '6281211110001', 'id' => 'wamid.E1',
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $asked->body]]]]);
        $this->assertNotNull($asked->fresh()->confirmed_at);

        $this->customerSays('Ya boleh kak', 'wamid.R1');
        $consent = WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->sole();
        $this->assertSame(['yes', 'reply', (int) $this->customer->id], [$consent->status, $consent->source, (int) $consent->customer_id]);

        $this->open('promo', $a->id)->assertCreated()->assertJsonPath('data.text', 'Kak Bu Sari, telur diskon 10% sampai 31 Des di Toko Contoh 🎄');
        $this->open('promo', $b->id)->assertStatus(422)->assertJsonPath('message', 'A promo was already sent in the last 30 days.');
        $this->travelTo(Carbon::parse('2027-01-25 09:00:00', 'Asia/Jakarta'));
        $this->open('promo', $a->id)->assertStatus(422)->assertJsonPath('message', 'This promo was already sent to this customer.');
        $this->open('promo', $b->id)->assertCreated();
    }

    public function test_stop_ends_everything_and_the_admin_can_record_an_answer(): void
    {
        $this->enable();
        $this->customerSays('STOP', 'wamid.S1');
        $this->assertSame(['no', 'keyword'], [WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->sole()->status, WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->sole()->source]);
        $this->open('follow_up')->assertStatus(422)->assertJsonPath('message', 'The customer asked not to receive follow-ups or promos.');
        $this->open('opt_in')->assertStatus(422);

        // Asked in person later: the admin records the yes
        $this->actingAs($this->owner)->putJson("/api/v1/crm/outreach/customers/{$this->customer->id}/consent", ['status' => 'yes', 'note' => 'ditanya di toko'])
            ->assertOk()->assertJsonPath('data.consent.status', 'yes');
        $this->open('follow_up')->assertCreated();

        // A reply without a question asked first never decides anything
        $other = Customer::factory()->create(['merchant_id' => $this->merchant->id, 'phone' => '081211110009']);
        $this->webhook('messages', ['messages' => [['from' => '6281211110009', 'id' => 'wamid.X', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'ya']]]]);
        $this->assertSame(0, WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('wa_id', '6281211110009')->count());
        unset($other);
    }

    public function test_options_explain_each_button_and_merchants_stay_apart(): void
    {
        $this->enable();
        WaOutreachPromo::create(['merchant_id' => $this->merchant->id, 'name' => 'Promo Natal', 'body' => 'Diskon', 'ends_on' => '2026-12-31']);
        WaOutreachPromo::create(['merchant_id' => $this->merchant->id, 'name' => 'Sudah lewat', 'body' => 'x', 'ends_on' => '2026-12-01']); // not running
        $res = $this->actingAs($this->owner)->getJson("/api/v1/crm/outreach/customers/{$this->customer->id}")->assertOk();
        $options = collect($res->json('data.options'))->keyBy(fn ($o) => $o['kind'] . ($o['name'] ? ':' . $o['name'] : ''));
        $this->assertSame(['follow_up', 'opt_in', 'promo:Promo Natal'], $options->keys()->all());
        $this->assertTrue($options['follow_up']['check']['allowed']);
        $this->assertSame('no_consent', $options['promo:Promo Natal']['check']['reason']);

        $other = Merchant::factory()->create();
        $stranger = Customer::factory()->create(['merchant_id' => $other->id, 'phone' => '081299990000']);
        $this->actingAs($this->owner)->getJson("/api/v1/crm/outreach/customers/{$stranger->id}")->assertNotFound();
        $this->actingAs($this->owner)->postJson('/api/v1/crm/outreach/open', ['customer_id' => $stranger->id, 'kind' => 'follow_up'])->assertNotFound();
        $this->actingAs($this->owner)->putJson('/api/v1/whatsapp/outreach/promos/' . WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->first()->id, ['name' => 'x', 'body' => 'y'])->assertOk();
        $otherOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $other->id]);
        $this->actingAs($otherOwner)->putJson('/api/v1/whatsapp/outreach/promos/' . WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->first()->id, ['name' => 'x', 'body' => 'y'])->assertNotFound();
    }
}
