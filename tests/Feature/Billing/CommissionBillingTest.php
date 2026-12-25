<?php

namespace Tests\Feature\Billing;

use App\Models\BillingInvoice;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\User;
use App\Services\Billing\AgreementService;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Hontal Delivery billing with fictional merchants: revenue share (5% of net product sales of eligible orders, after the
 * customer baseline is locked) and prorated subscriptions, the monthly invoice and its manual payment, and who can see
 * what.
 */
class CommissionBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Merchant $shop;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
        $this->shop = Merchant::factory()->create(['company_name' => 'Toko Contoh']);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->shop->id]);
    }

    private function customer(string $createdAt = '2026-06-01 09:00:00', ?string $phone = null, ?Merchant $m = null): Customer
    {
        $c = Customer::factory()->create(['merchant_id' => ($m ?? $this->shop)->id, 'customer_name' => 'Pelanggan ' . Str::random(4),
            'phone' => $phone ?? '0800' . random_int(10000000, 99999999)]);
        DB::table('customers')->where('id', $c->id)->update(['created_at' => $createdAt]);

        return $c;
    }

    /** An order with raw dates (the same in SQLite and MariaDB); delivered ones get a delivery time */
    private function order(Customer $c, string $day, string $status = 'delivered', float $value = 100000, ?string $recordedAt = null, ?string $deliveredAt = null): DeliveryOrder
    {
        $o = DeliveryOrder::factory()->create(['merchant_id' => $c->merchant_id, 'customer_id' => $c->id, 'customer_phone' => $c->phone, 'status' => 'pending', 'order_value' => $value]);
        DB::table('delivery_orders')->where('id', $o->id)->update(['status' => $status, 'requested_delivery_date' => $day,
            'order_created_at' => $recordedAt ?? "{$day} 07:00:00",
            'delivered_at' => $status === 'delivered' ? ($deliveredAt ?? "{$day} 11:00:00") : null]);

        return $o->fresh();
    }

    private function agreement(array $data, ?Merchant $m = null, bool $activate = true): MerchantAgreement
    {
        // These tests cover the old rule (new customers after the baseline); new agreements default to every delivery order
        $data += $data['model'] === 'revenue_share' ? ['commission_basis' => 'new_customers'] : [];
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/billing/merchants/' . ($m ?? $this->shop)->id . '/agreements', $data)
            ->assertCreated()->json('data.id');
        if ($activate) {
            $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$id}/activate")->assertOk();
        }

        return MerchantAgreement::withoutGlobalScopes()->findOrFail($id);
    }

    private function lock(MerchantAgreement $a, string $launch = '2027-01-01', ?string $at = null): void
    {
        if ($at) {
            $this->travelTo(CarbonImmutable::parse($at, 'Asia/Jakarta'));
        }
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/lock", ['acquisition_launched_on' => $launch, 'confirm' => true])->assertOk();
        if ($at) {
            $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        }
    }

    /** A revenue-share agreement from 1 Jan 2027 whose baseline was locked on 3 Jan (WA Ads from 4 Jan) */
    private function revenueShare(string $start = '2027-01-01', ?string $end = null): MerchantAgreement
    {
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => $start, 'ends_on' => $end, 'onboarding_started_on' => $start]);
        $this->lock($a, '2027-01-04', '2027-01-03 17:00:00');

        return $a->fresh();
    }

    private function preview(MerchantAgreement $a, string $month = '2027-01'): array
    {
        return $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/agreements/{$a->id}/preview?month={$month}")->assertOk()->json('data');
    }

    private function issue(MerchantAgreement $a, string $month = '2027-01', int $status = 201): array
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => $month])->assertStatus($status)->json();
    }

    // ── Existing merchants ───────────────────────────────────────────────────

    public function test_a_merchant_without_an_agreement_has_no_commission_and_no_invoice(): void
    {
        $this->order($this->customer(), '2027-01-15');
        $row = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/billing/overview?month=2027-01')->assertOk()->json('data.merchants'))
            ->firstWhere('merchant_id', $this->shop->id);
        $this->assertSame([1, null, null, null, null], [$row['orders'], $row['model'], $row['eligible_amount'], $row['amount_due'], $row['invoice']]);
        $this->assertSame([[], [], []], array_values(array_intersect_key(
            $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->json('data'), array_flip(['agreements', 'month', 'invoices']))));
        $this->assertSame([0, 0, 0], [MerchantAgreement::withoutGlobalScopes()->count(), BillingInvoice::withoutGlobalScopes()->count(), DB::table('commission_order_snapshots')->count()]);
    }

    public function test_a_draft_agreement_bills_nothing_until_hontal_activates_it(): void
    {
        $this->order($this->customer(), '2027-01-15');
        $draft = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01'], activate: false);
        $this->assertSame([null, 0], [$this->preview($draft)['period_start'], $this->preview($draft)['amount_due']]);
        $this->issue($draft, status: 422);
    }

    // ── Customer baseline and onboarding ────────────────────────────────────

    public function test_the_import_button_is_hidden_until_hontal_turns_it_on_and_the_baseline_lock_hides_it_again(): void
    {
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->shop->id]);
        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.customer_import', false);
        $this->actingAs($this->owner)->postJson('/api/v1/customers/import', [])->assertForbidden();
        foreach ([$this->owner, $dispatcher] as $client) { // the client cannot switch it on
            $this->actingAs($client)->postJson("/api/v1/admin/billing/merchants/{$this->shop->id}/customer-import", ['enabled' => true])->assertForbidden();
        }

        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/merchants/{$this->shop->id}/customer-import", ['enabled' => true, 'reason' => 'Onboarding import'])
            ->assertOk()->assertJsonPath('data.enabled', true);
        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.customer_import', true);
        $this->actingAs($this->owner)->postJson('/api/v1/customers/import', [])->assertStatus(422); // open: only the file is missing

        $this->lock($a, '2027-01-04');
        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.customer_import', false);
        $this->actingAs($this->owner)->postJson('/api/v1/customers/import', [])->assertForbidden();
        $audit = DB::table('merchant_admin_events')->where('merchant_id', $this->shop->id)->orderBy('id')->get();
        $this->assertSame([['off', 'on', 'Onboarding import'], ['on', 'off', 'Customer baseline locked']], $audit->map(fn ($e) => [$e->old_value, $e->new_value, $e->reason])->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $audit->pluck('user_id')->all());
    }

    public function test_customers_in_the_locked_baseline_never_count_and_customers_recorded_after_it_do_from_any_channel(): void
    {
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01', 'onboarding_started_on' => '2027-01-01']);
        $legacy = $this->customer('2025-05-01 09:00:00');                 // already in Hontal
        $imported = $this->customer('2027-01-02 10:00:00');               // imported during onboarding
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/start")->assertOk();
        $review = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/agreements/{$a->id}/baseline")->assertOk()->json('data');
        $this->assertSame([2, 1, false], [$review['customers'], $review['added_since_onboarding'], $review['locked']]);
        $this->lock($a, '2027-01-04', '2027-01-03 17:00:00');

        $byAdmin = $this->customer('2027-01-05 09:00:00');                // created by the client's admin
        $byWhatsApp = $this->customer('2027-01-06 09:00:00');             // created by the WhatsApp integration
        $offline = $this->customer('2027-01-07 09:00:00');                // an offline sale entered in Hontal
        foreach ([$legacy, $imported, $byAdmin, $byWhatsApp, $offline] as $c) {
            $this->order($c, '2027-01-20', value: 100000);
        }
        $p = $this->preview($a->fresh());
        $this->assertSame([5, 3, 300000.0, 15000, ['existing_customer' => 2]], [$p['orders'], $p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due'], $p['excluded_by_reason']]);
        $this->assertEqualsCanonicalizing([$legacy->id, $imported->id], DB::table('merchant_agreement_customers')->where('agreement_id', $a->id)->pluck('customer_id')->all());
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/lock", ['acquisition_launched_on' => '2027-01-04', 'confirm' => true])->assertStatus(422);
        $locked = MerchantAgreement::withoutGlobalScopes()->find($a->id);
        $this->assertSame(['2027-01-01', '2027-01-04'], [$locked->onboarding_started_on->toDateString(), $locked->acquisition_launched_on->toDateString()]);
        $this->assertNotNull($locked->baseline_created_at);
    }

    public function test_nothing_counts_until_the_baseline_is_locked(): void
    {
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-20');
        $p = $this->preview($a);
        $this->assertSame([false, 0, ['baseline_not_locked' => 1]], [$p['baseline_locked'], $p['amount_due'], $p['excluded_by_reason']]);
    }

    public function test_a_baseline_customer_entered_again_or_merged_stays_existing(): void
    {
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $old = $this->customer('2026-03-01 09:00:00', '0812-1111-2222');
        $this->lock($a, '2027-01-04', '2027-01-03 17:00:00');
        $again = $this->customer('2027-01-08 09:00:00', '+62 812 1111 2222');  // the same person, typed again
        $later = $this->customer('2027-01-09 09:00:00', '0813-5555-6666');    // imported after the lock, a new number
        $this->order($again, '2027-01-20', value: 100000);
        $this->order($later, '2027-01-21', value: 40000);
        $p = $this->preview($a->fresh());
        $this->assertSame([1, 40000.0, ['existing_customer' => 1]], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['excluded_by_reason']]);

        AgreementService::customersMerged($this->shop->id, $later->id, [$old->id]); // merged into a newer record
        $this->assertSame(0, $this->preview($a->fresh())['eligible_orders']);
        $this->assertTrue(DB::table('merchant_agreement_customers')->where('agreement_id', $a->id)->where('customer_id', $later->id)->where('reason', 'merged')->exists());

        // An exceptional correction by Hontal, always logged
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/correct", ['action' => 'remove', 'customer_ids' => [$later->id], 'reason' => 'Wrongly merged'])->assertOk();
        $this->assertSame(1, $this->preview($a->fresh())['eligible_orders']);
        $this->actingAs($this->owner)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/correct", ['action' => 'add', 'customer_ids' => [$later->id], 'reason' => 'client tries'])->assertForbidden();
        $this->assertSame('baseline_corrected', DB::table('merchant_agreement_events')->where('agreement_id', $a->id)->latest('id')->value('action'));
    }

    // ── Commission ───────────────────────────────────────────────────────────

    public function test_commission_is_5_percent_of_net_products_without_delivery_fee_the_same_for_pos_whatsapp_and_manual_orders(): void
    {
        $a = $this->revenueShare();
        $c = $this->customer('2027-01-05 09:00:00');
        $pos = $this->order($c, '2027-01-10', value: 100000); // POS: 100.000 - 10.000 discount + 10.000 delivery fee
        DB::table('pos_transactions')->insert(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->shop->id, 'transaction_number' => 'POS-1', 'type' => 'delivery',
            'delivery_order_id' => $pos->id, 'subtotal' => 100000, 'discount' => 10000, 'delivery_fee' => 10000, 'total' => 100000, 'created_at' => now(), 'updated_at' => now()]);
        $chat = $this->order($c, '2027-01-11', value: 50000);  // WhatsApp chat order: priced product lines
        DB::table('order_line_items')->insert([
            ['merchant_id' => $this->shop->id, 'delivery_order_id' => $chat->id, 'name' => 'Telur 1 kg', 'quantity' => 1, 'unit_price' => 30000, 'line_total' => 30000, 'source' => 'chat', 'position' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->shop->id, 'delivery_order_id' => $chat->id, 'name' => 'Susu 1 L', 'quantity' => 1, 'unit_price' => 20000, 'line_total' => 20000, 'source' => 'chat', 'position' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->order($c, '2027-01-12', value: 30000);          // entered by the admin: the products' value
        $p = $this->preview($a);
        $lines = collect($p['lines'])->keyBy('order_id');
        $this->assertSame([90000.0, 10000.0, 'pos'], [(float) $lines[$pos->id]['amount'], (float) $lines[$pos->id]['delivery_fee'], $lines[$pos->id]['basis']]);
        $this->assertSame([50000.0, 'chat'], [(float) $lines[$chat->id]['amount'], $lines[$chat->id]['basis']]);
        $this->assertSame([3, 170000.0, 8500], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due']]);
        $this->assertSame((int) round(170000 * 0.05), $p['amount_due']);
    }

    public function test_cancelled_before_delivery_is_excluded_and_a_delivered_order_refunded_later_still_counts(): void
    {
        $a = $this->revenueShare();
        $c = $this->customer('2027-01-05 09:00:00');
        $o = DeliveryOrder::factory()->create(['merchant_id' => $this->shop->id, 'customer_id' => $c->id, 'customer_phone' => $c->phone, 'order_value' => 100000, 'status' => 'pending']);
        DB::table('delivery_orders')->where('id', $o->id)->update(['requested_delivery_date' => '2027-01-15', 'order_created_at' => '2027-01-14 18:00:00']);
        $this->travelTo(CarbonImmutable::parse('2027-01-15 11:00:00', 'Asia/Jakarta'));
        app(OrderService::class)->transition($o->fresh(), 'delivered', $this->owner);  // delivered: its amount is stored
        $this->travelTo(CarbonImmutable::parse('2027-01-18 09:00:00', 'Asia/Jakarta'));
        app(OrderService::class)->transition($o->fresh(), 'cancelled', $this->owner, ['reason' => 'Refund: product returned']);
        DB::table('delivery_orders')->where('id', $o->id)->update(['order_value' => 0]);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $this->order($c, '2027-01-16', 'cancelled', 70000); // cancelled before delivery

        $this->assertSame(100000.0, (float) DB::table('commission_order_snapshots')->where('order_id', $o->id)->value('commissionable_amount'));
        $p = $this->preview($a);
        $this->assertSame([1, 100000.0, 5000, 1, ['cancelled' => 1]], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due'], $p['cancelled_orders'], $p['excluded_by_reason']]);
        $refunded = collect($p['lines'])->firstWhere('order_id', $o->id);
        $this->assertSame(['cancelled', true, '2027-01-15'], [$refunded['order_status'], $refunded['included'], $refunded['delivery_date']]);
    }

    public function test_orders_outside_the_agreement_or_recorded_before_it_never_count(): void
    {
        $c = $this->customer('2026-12-20 09:00:00'); // in Hontal before the lock: in the baseline
        $a = $this->revenueShare('2027-01-10', '2027-01-25');
        $n = $this->customer('2027-01-12 09:00:00');
        $this->order($n, '2027-01-09');                                         // delivered before the agreement
        $this->order($n, '2027-01-12', recordedAt: '2027-01-08 09:00:00');      // recorded before it started
        $this->order($n, '2027-01-20', value: 60000);
        $this->order($n, '2027-01-28');                                         // delivered after it ended
        $this->order($c, '2027-01-21');
        $p = $this->preview($a);
        $this->assertSame(['2027-01-10', '2027-01-25'], [$p['period_start'], $p['period_end']]);
        $this->assertSame([1, 60000.0, 3000, ['before_agreement' => 1, 'existing_customer' => 1]], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due'], $p['excluded_by_reason']]);
        $this->assertSame(0, $this->preview($a, '2027-02')['amount_due']);
    }

    // ── Subscription ─────────────────────────────────────────────────────────

    public function test_subscription_is_2_million_a_month_prorated_for_partial_months_and_never_charges_commission(): void
    {
        $full = $this->agreement(['model' => 'subscription', 'starts_on' => '2026-12-01', 'ends_on' => '2027-03-10']);
        $this->order($this->customer(), '2027-01-15', value: 900000);
        $this->assertSame([2000000, null, ['days' => 31, 'month_days' => 31]], [$this->preview($full)['amount_due'], $this->preview($full)['commission_rate'], $this->preview($full)['proration']]);
        $this->assertSame(2000000, $this->preview($full, '2027-02')['amount_due']);           // February 2027, 28 days, full
        $this->assertSame((int) round(2000000 * 10 / 31), $this->preview($full, '2027-03')['amount_due']); // ends 10 March: 645.161

        $other = Merchant::factory()->create();
        $mid = $this->agreement(['model' => 'subscription', 'starts_on' => '2027-01-16'], $other);
        $this->assertSame((int) round(2000000 * 16 / 31), $this->preview($mid)['amount_due']); // from the 16th: 1.032.258
        $feb = $this->agreement(['model' => 'subscription', 'starts_on' => '2027-02-15'], Merchant::factory()->create());
        $this->assertSame(1000000, $this->preview($feb, '2027-02')['amount_due']);              // 14 of 28 days
        $leap = $this->agreement(['model' => 'subscription', 'starts_on' => '2028-02-15'], Merchant::factory()->create());
        $this->assertSame([(int) round(2000000 * 15 / 29), 29], [$this->preview($leap, '2028-02')['amount_due'], $this->preview($leap, '2028-02')['proration']['month_days']]);
        $invoice = $this->issue($full)['data'];
        $this->assertSame(['subscription', 2000000, 0], [$invoice['type'], $invoice['amount_due'], $invoice['eligible_orders']]);
    }

    // ── Later contracts ──────────────────────────────────────────────────────

    public function test_a_renewal_without_a_gap_keeps_the_baseline_and_customers_won_before_stay_commissionable(): void
    {
        $first = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-31']);
        $old = $this->customer('2026-05-01 09:00:00');
        $this->lock($first, '2026-10-05', '2026-10-04 17:00:00');
        $won = $this->customer('2026-11-15 09:00:00'); // acquired during the first agreement
        $renewal = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->order($won, '2027-01-10', value: 100000);
        $this->order($old, '2027-01-11', value: 100000);
        $this->assertSame([$first->id, true], [$renewal->baseline_inherited_from, $renewal->baselineLocked()]);
        $p = $this->preview($renewal);
        $this->assertSame([1, 5000, ['existing_customer' => 1]], [$p['eligible_orders'], $p['amount_due'], $p['excluded_by_reason']]);

        // Extending the same agreement before it expires keeps it as it is
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/billing/agreements/{$renewal->id}", ['ends_on' => '2027-06-30'])->assertOk();
        $this->assertSame(5000, $this->preview($renewal->fresh())['amount_due']);
    }

    public function test_a_new_agreement_after_a_gap_needs_a_new_baseline(): void
    {
        $first = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2026-09-01', 'ends_on' => '2026-11-30']);
        $this->lock($first, '2026-09-05', '2026-09-04 17:00:00');
        $wonBefore = $this->customer('2026-10-10 09:00:00');
        $second = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->assertNull($second->baseline_inherited_from);
        $this->order($wonBefore, '2027-01-20');
        $this->assertSame(['baseline_not_locked' => 1], $this->preview($second)['excluded_by_reason']);
        $this->lock($second, '2027-01-04', '2027-01-03 17:00:00');
        $newSince = $this->customer('2027-01-05 09:00:00');
        $this->order($newSince, '2027-01-21', value: 80000);
        $p = $this->preview($second->fresh());
        $this->assertSame([1, 4000, ['existing_customer' => 1]], [$p['eligible_orders'], $p['amount_due'], $p['excluded_by_reason']]);
    }

    // ── Invoices ─────────────────────────────────────────────────────────────

    public function test_invoice_with_bank_details_duplicate_prevention_payment_report_verification_and_void_reissue(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/billing/settings', ['bank_name' => 'BNI', 'bank_account_holder' => 'PT Contoh Demo', 'bank_account_number' => '0000000001'])->assertOk();
        $this->actingAs($this->owner)->putJson('/api/v1/admin/billing/settings', ['bank_name' => 'X'])->assertForbidden();
        $a = $this->revenueShare();
        $o = $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-15', value: 100000);
        $first = $this->issue($a);
        $this->assertSame([true, 'HDL-202701-0001', 5000, 'BNI', 'PT Contoh Demo', '0000000001'],
            [$first['created'], $first['data']['number'], $first['data']['amount_due'], $first['data']['bank_name'], $first['data']['bank_account_holder'], $first['data']['bank_account_number']]);
        $this->assertStringContainsString('BNI 0000000001 a.n. PT Contoh Demo', $first['data']['payment_instructions']);
        $again = $this->issue($a, status: 200);
        $this->assertSame([false, $first['data']['id'], 1], [$again['created'], $again['data']['id'], BillingInvoice::withoutGlobalScopes()->count()]);

        // Later edits do not change the issued invoice; a void and re-issue does, traceably
        DB::table('delivery_orders')->where('id', $o->id)->update(['order_value' => 120000]);
        $this->assertSame(5000, $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$first['data']['id']}")->json('data.amount_due'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$first['data']['id']}/void", ['reason' => 'Order value corrected'])->assertOk()->assertJsonPath('data.status', 'void');
        $replacement = $this->issue($a)['data'];
        $this->assertSame([6000, $first['data']['id'], 'HDL-202701-0002'], [$replacement['amount_due'], $replacement['replaces_invoice_id'], $replacement['number']]);

        $this->actingAs($this->owner)->postJson("/api/v1/billing/invoices/{$replacement['id']}/payment", ['reference' => 'Transfer 12 Feb, ref 778'])
            ->assertOk()->assertJsonPath('data.status', 'issued');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$replacement['id']}/paid", ['paid_on' => '2027-02-12', 'reference' => 'Mutasi 778'])
            ->assertOk()->assertJsonPath('data.status', 'paid');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$replacement['id']}/void", ['reason' => 'Too late now'])->assertStatus(422);
        $this->assertSame(['issued', 'client_reported', 'paid'], array_column($this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$replacement['id']}")->json('data.events'), 'action'));
        $this->assertSame(['issued', 'voided'], DB::table('billing_invoice_events')->where('invoice_id', $first['data']['id'])->orderBy('id')->pluck('action')->all());
    }

    public function test_months_are_invoiced_only_after_they_end_and_never_outside_the_agreement(): void
    {
        $a = $this->revenueShare('2027-01-01');
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-02-05');
        $this->issue($a, '2027-02', 422);
        $this->assertSame(5000, $this->preview($a, '2027-02')['amount_due']); // an estimate until then
        $this->issue($a, '2026-12', 422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/end", ['last_day' => '2027-01-31'])->assertOk();
        $this->issue($a, '2027-02', 422);
        $this->issue($a)['data'];
        $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->assertJsonCount(1, 'data.invoices');
    }

    public function test_agreements_never_overlap_and_billed_dates_are_protected(): void
    {
        $rs = $this->revenueShare('2027-01-01');
        $sub = $this->agreement(['model' => 'subscription', 'starts_on' => '2027-01-15'], activate: false);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$sub->id}/activate")->assertStatus(422);
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/billing/agreements/{$rs->id}", ['commission_rate' => 3])->assertStatus(422);
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-20');
        $this->issue($rs);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$rs->id}/end", ['last_day' => '2027-01-15'])->assertStatus(422);
    }

    // ── Dashboard and permissions ───────────────────────────────────────────

    public function test_daily_and_monthly_sales_add_up(): void
    {
        $c = $this->customer();
        $this->order($c, '2027-01-03', 'delivered', 100000);
        $this->order($c, '2027-01-03', 'cancelled', 50000);
        $this->order($c, '2027-01-31', 'delivered', 25000);
        $s = $this->actingAs($this->owner)->getJson('/api/v1/billing/summary?month=2027-01')->assertOk()->json('data');
        $this->assertCount(31, $s['days']);
        $this->assertSame(['orders' => 3, 'completed' => 2, 'cancelled' => 1, 'sales' => 125000], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $s['totals']));
        $this->assertSame(array_sum(array_column($s['days'], 'orders')), $s['totals']['orders']);
    }

    public function test_who_can_see_what(): void
    {
        $other = Merchant::factory()->create(['company_name' => 'Usaha Lain']);
        $otherOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $other->id]);
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->shop->id]);
        $driver = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->shop->id]);
        $a = $this->revenueShare();
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-15');
        $this->order($this->customer('2027-01-05 09:00:00', null, $other), '2027-01-15', value: 999000);
        $invoice = $this->issue($a)['data'];

        $this->actingAs($this->admin)->getJson('/api/v1/admin/billing/overview')->assertOk();
        foreach ([$this->owner, $dispatcher, $driver] as $u) {
            $this->actingAs($u)->getJson('/api/v1/admin/billing/overview')->assertForbidden();
            $this->actingAs($u)->getJson("/api/v1/admin/billing/agreements/{$a->id}/baseline")->assertForbidden();
            $this->actingAs($u)->postJson("/api/v1/admin/billing/invoices/{$invoice['id']}/paid", ['paid_on' => '2027-02-01'])->assertForbidden();
        }
        $this->actingAs($dispatcher)->getJson('/api/v1/billing/summary?month=2027-01')->assertOk()->assertJsonPath('data.totals.orders', 1);
        $this->actingAs($dispatcher)->getJson('/api/v1/billing/account')->assertForbidden();
        $this->actingAs($dispatcher)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertForbidden();
        $this->actingAs($driver)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->actingAs($driver)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertForbidden();
        $this->actingAs($otherOwner)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertNotFound();
        $this->actingAs($otherOwner)->postJson("/api/v1/billing/invoices/{$invoice['id']}/payment", ['reference' => 'x123'])->assertNotFound();
        $this->assertSame([], $this->actingAs($otherOwner)->getJson('/api/v1/billing/account?month=2027-01')->json('data.invoices'));
        $this->actingAs($otherOwner)->getJson('/api/v1/billing/summary?month=2027-01')->assertJsonPath('data.totals.orders', 1);
        $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->assertJsonCount(1, 'data.invoices')
            ->assertJsonMissingPath('data.agreements.0.notes');
    }
}
