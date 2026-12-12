<?php

namespace Tests\Feature\Billing;

use App\Models\BillingInvoice;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hontal Delivery billing with fictional merchants: revenue share (5% of eligible orders) and subscription agreements,
 * the monthly invoice and its manual payment, and who can see what.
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

    private function customer(?Merchant $m = null, string $createdAt = '2026-06-01 09:00:00', string $name = 'Bu Contoh'): Customer
    {
        $c = Customer::factory()->create(['merchant_id' => ($m ?? $this->shop)->id, 'customer_name' => $name]);
        DB::table('customers')->where('id', $c->id)->update(['created_at' => $createdAt]);

        return $c;
    }

    /** An order for a delivery date, recorded at a time (raw dates: the same in SQLite and MariaDB) */
    private function order(Customer $c, string $date, string $status = 'delivered', float $value = 100000, ?string $recordedAt = null): DeliveryOrder
    {
        $o = DeliveryOrder::factory()->create(['merchant_id' => $c->merchant_id, 'customer_id' => $c->id, 'status' => $status, 'order_value' => $value]);
        DB::table('delivery_orders')->where('id', $o->id)->update(['requested_delivery_date' => $date, 'order_created_at' => $recordedAt ?? "{$date} 07:00:00"]);

        return $o;
    }

    private function agreement(array $data, ?Merchant $m = null, bool $activate = true): MerchantAgreement
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/billing/merchants/' . ($m ?? $this->shop)->id . '/agreements', $data)
            ->assertCreated()->json('data.id');
        if ($activate) {
            $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$id}/activate")->assertOk();
        }

        return MerchantAgreement::withoutGlobalScopes()->findOrFail($id);
    }

    private function issue(MerchantAgreement $a, string $month = '2027-01', int $status = 201): array
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => $month])->assertStatus($status)->json();
    }

    private function preview(MerchantAgreement $a, string $month = '2027-01'): array
    {
        return $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/agreements/{$a->id}/preview?month={$month}")->assertOk()->json('data');
    }

    public function test_a_merchant_without_an_agreement_has_no_commission_and_no_invoice(): void
    {
        $this->order($this->customer(), '2027-01-15');
        $row = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/billing/overview?month=2027-01')->assertOk()->json('data.merchants'))
            ->firstWhere('merchant_id', $this->shop->id);
        $this->assertSame([1, null, null, null, null], [$row['orders'], $row['model'], $row['eligible_amount'], $row['amount_due'], $row['invoice']]);
        $account = $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->json('data');
        $this->assertSame([[], [], []], [$account['agreements'], $account['month'], $account['invoices']]);
        $this->assertSame(0, BillingInvoice::withoutGlobalScopes()->count());
        $this->assertSame(0, MerchantAgreement::withoutGlobalScopes()->count()); // nothing is created for existing merchants
    }

    public function test_a_draft_agreement_bills_nothing_until_hontal_activates_it(): void
    {
        $this->order($this->customer(), '2027-01-15');
        $draft = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01'], activate: false);
        $this->assertSame([null, 0], [$this->preview($draft)['period_start'], $this->preview($draft)['amount_due']]);
        $this->issue($draft, status: 422);
    }

    public function test_subscription_shows_the_monthly_fee_and_no_commission(): void
    {
        $this->order($this->customer(), '2027-01-15', value: 900000);
        $a = $this->agreement(['model' => 'subscription', 'starts_on' => '2026-12-01']);
        $this->assertSame([null, 2000000], [(float) $a->commission_rate ?: null, $a->monthly_fee]);
        $invoice = $this->issue($a)['data'];
        $this->assertSame(['subscription', 2000000, 0, null], [$invoice['type'], $invoice['amount_due'], $invoice['eligible_orders'], $invoice['commission_rate']]);
        $this->assertSame(0, DB::table('billing_invoice_lines')->count());
    }

    public function test_delivered_orders_from_any_channel_count_at_5_percent_and_cancelled_orders_do_not(): void
    {
        $c = $this->customer();
        $this->order($c, '2027-01-05', 'delivered', 100000);  // ordered on WhatsApp
        $this->order($c, '2027-01-06', 'delivered', 50000);   // ordered in person, entered in Hontal by the admin
        $this->order($c, '2027-01-07', 'cancelled', 80000);
        $this->order($c, '2027-01-08', 'failed', 30000);
        $this->order($c, '2027-01-09', 'pending', 20000);
        $this->order($c, '2027-02-01', 'delivered', 70000);   // next month
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $p = $this->preview($a);
        $this->assertSame([5, 2, 150000.0, 1, 3, 7500], [$p['orders'], $p['eligible_orders'], (float) $p['eligible_amount'], $p['cancelled_orders'], $p['excluded_orders'], $p['amount_due']]);
        $this->assertSame(['cancelled' => 1, 'not_completed' => 2], $p['excluded_by_reason']);
        $this->assertSame((int) round(150000 * 0.05), $p['amount_due']); // = eligible order values × 5%
    }

    public function test_orders_recorded_before_the_agreement_are_never_back_billed(): void
    {
        $c = $this->customer();
        $this->order($c, '2027-01-08', 'delivered', 100000);                          // before the agreement's days
        $this->order($c, '2027-01-12', 'delivered', 200000, '2027-01-05 09:00:00');   // recorded before it started
        $this->order($c, '2027-01-12', 'delivered', 300000, '2027-01-11 09:00:00');
        $p = $this->preview($this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-10']));
        $this->assertSame(['2027-01-10', '2027-01-31'], [$p['period_start'], $p['period_end']]);
        $this->assertSame([2, 1, 300000.0, 15000], [$p['orders'], $p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due']]);
        $this->assertSame(['before_agreement' => 1], $p['excluded_by_reason']);
    }

    public function test_a_repeat_customer_counts_under_a_first_agreement(): void
    {
        $regular = $this->customer(createdAt: '2025-03-01 09:00:00');
        $this->order($regular, '2026-12-20');
        $this->order($regular, '2027-01-20', value: 120000);
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->assertSame('all', $a->customer_scope);
        $this->assertSame([1, 6000], [$this->preview($a)['eligible_orders'], $this->preview($a)['amount_due']]);
    }

    public function test_an_issued_invoice_keeps_its_figures_when_orders_change_later(): void
    {
        $o = $this->order($this->customer(), '2027-01-15', 'delivered', 100000);
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $invoice = $this->issue($a)['data'];
        // Later the client records a refund or return by editing the order; the issued invoice does not change
        DB::table('delivery_orders')->where('id', $o->id)->update(['order_value' => 40000, 'status' => 'cancelled']);
        $again = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame([5000, 100000.0, 'delivered', true], [$again['amount_due'], (float) $again['lines'][0]['amount'], $again['lines'][0]['order_status'], $again['lines'][0]['included']]);
        $this->assertSame(0, $this->preview($a)['amount_due']); // only a void and re-issue would pick the change up
    }

    public function test_after_the_agreement_ends_nothing_new_is_billed_and_old_invoices_stay(): void
    {
        $c = $this->customer();
        $this->order($c, '2027-01-15', value: 100000);
        $this->order($c, '2027-01-25', value: 100000);
        $this->order($c, '2027-02-03', value: 100000);
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/end", ['last_day' => '2027-01-20', 'reason' => 'Contract terminated'])
            ->assertOk()->assertJsonPath('data.status', 'terminated');
        $p = $this->preview($a);
        $this->assertSame(['2027-01-20', 1, 5000], [$p['period_end'], $p['eligible_orders'], $p['amount_due']]);
        $invoice = $this->issue($a)['data'];
        $this->assertSame(0, $this->preview($a, '2027-02')['amount_due']);
        $this->issue($a, '2027-02', 422);
        $this->actingAs($this->owner)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('data.amount_due', 5000);
    }

    public function test_a_later_agreement_only_bills_customers_that_are_new_since_it_started(): void
    {
        $old = $this->customer(createdAt: '2026-05-01 09:00:00', name: 'Pak Lama');
        $midway = $this->customer(createdAt: '2026-12-15 09:00:00', name: 'Bu Tengah'); // joined between the two agreements
        $first = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2026-10-01', 'ends_on' => '2026-11-30']);
        $second = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $new = $this->customer(createdAt: '2027-01-05 08:00:00', name: 'Bu Baru');
        $this->order($old, '2027-01-10', value: 100000);
        $this->order($midway, '2027-01-11', value: 100000);
        $this->order($new, '2027-01-12', value: 200000);

        $this->assertSame(['all', 'new_only'], [$first->customer_scope, $second->customer_scope]);
        $this->assertEqualsCanonicalizing([$old->id, $midway->id], DB::table('merchant_agreement_customers')->where('agreement_id', $second->id)->pluck('customer_id')->all());
        $p = $this->preview($second);
        $this->assertSame([1, 200000.0, 10000, ['existing_customer' => 2]], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due'], $p['excluded_by_reason']]);

        // Identified by customer ID: a renamed customer keeps its status; merging duplicates never turns an existing customer into a new one
        DB::table('customers')->where('id', $old->id)->update(['customer_name' => 'Pak Lama (ganti nama)']);
        $dupe = $this->customer(createdAt: '2027-01-06 08:00:00', name: 'Bu Baru'); // a duplicate of "Bu Baru"
        \App\Services\Billing\AgreementService::customersMerged($this->shop->id, $dupe->id, [$old->id]);
        $this->assertTrue(DB::table('merchant_agreement_customers')->where('agreement_id', $second->id)->where('customer_id', $dupe->id)->where('reason', 'merged')->exists());
        $this->assertSame(10000, $this->preview($second)['amount_due']);
    }

    public function test_issuing_twice_returns_the_same_invoice_and_void_then_reissue_is_traceable(): void
    {
        $o = $this->order($this->customer(), '2027-01-15', 'delivered', 100000);
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $first = $this->issue($a);
        $second = $this->issue($a, status: 200);
        $this->assertSame([true, false, $first['data']['id']], [$first['created'], $second['created'], $second['data']['id']]);
        $this->assertSame(1, BillingInvoice::withoutGlobalScopes()->count());
        $this->assertMatchesRegularExpression('/^HDL-202701-0001$/', $first['data']['number']);
        $this->assertSame('Hubungi Hontal untuk instruksi pembayaran: WhatsApp +62 851-7958-4244 · dhani@hontal.id', $first['data']['payment_instructions']);

        // A correction: void, then issue again from today's data
        DB::table('delivery_orders')->where('id', $o->id)->update(['order_value' => 120000]);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$first['data']['id']}/void", ['reason' => 'Order value corrected'])->assertOk()->assertJsonPath('data.status', 'void');
        $replacement = $this->issue($a)['data'];
        $this->assertSame([6000, $first['data']['id'], 'HDL-202701-0002'], [$replacement['amount_due'], $replacement['replaces_invoice_id'], $replacement['number']]);

        // Manual payment verification; a paid invoice can no longer be voided
        $this->actingAs($this->owner)->postJson("/api/v1/billing/invoices/{$replacement['id']}/payment", ['reference' => 'Transfer 12 Feb, ref 778'])
            ->assertOk()->assertJsonPath('data.status', 'issued')->assertJsonPath('data.client_reference', 'Transfer 12 Feb, ref 778');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$replacement['id']}/paid", ['paid_on' => '2027-02-12', 'reference' => 'Mutasi 778'])
            ->assertOk()->assertJsonPath('data.status', 'paid');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$replacement['id']}/void", ['reason' => 'Too late now'])->assertStatus(422);
        $events = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$replacement['id']}")->json('data.events');
        $this->assertSame(['issued', 'client_reported', 'paid'], array_column($events, 'action'));
        $this->assertSame(['issued', 'voided'], DB::table('billing_invoice_events')->where('invoice_id', $first['data']['id'])->orderBy('id')->pluck('action')->all());
    }

    public function test_the_current_month_cannot_be_invoiced_before_it_ends(): void
    {
        $this->order($this->customer(), '2027-02-05');
        $a = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $this->issue($a, '2027-02', 422);
        $this->assertSame(5000, $this->preview($a, '2027-02')['amount_due']); // shown as an estimate
    }

    public function test_agreements_never_overlap_and_billed_dates_are_protected(): void
    {
        $rs = $this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']);
        $sub = $this->agreement(['model' => 'subscription', 'starts_on' => '2027-01-15'], activate: false);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$sub->id}/activate")->assertStatus(422);
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/billing/agreements/{$rs->id}", ['commission_rate' => 3])->assertStatus(422);
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/billing/agreements/{$rs->id}", ['ends_on' => '2027-03-31', 'implementation_final_paid_on' => '2027-01-03'])->assertOk();
        $this->order($this->customer(), '2027-01-20');
        $this->issue($rs);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$rs->id}/end", ['last_day' => '2027-01-15'])->assertStatus(422);
        $this->assertSame(['created', 'activated', 'updated'], DB::table('merchant_agreement_events')->where('agreement_id', $rs->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_daily_and_monthly_sales_add_up(): void
    {
        $c = $this->customer();
        $this->order($c, '2027-01-03', 'delivered', 100000);
        $this->order($c, '2027-01-03', 'cancelled', 50000);
        $this->order($c, '2027-01-31', 'delivered', 25000);
        $s = $this->actingAs($this->owner)->getJson('/api/v1/billing/summary?month=2027-01')->assertOk()->json('data');
        $this->assertCount(31, $s['days']);
        $this->assertSame(['orders' => 3, 'completed' => 2, 'cancelled' => 1, 'sales' => 125000], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $s['totals']));
        $this->assertSame([2, 1, 100000.0], [$s['days'][2]['orders'], $s['days'][2]['cancelled'], (float) $s['days'][2]['sales']]);
        $this->assertSame(array_sum(array_column($s['days'], 'orders')), $s['totals']['orders']);
    }

    public function test_who_can_see_what(): void
    {
        $other = Merchant::factory()->create(['company_name' => 'Usaha Lain']);
        $otherOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $other->id]);
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->shop->id]);
        $driver = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->shop->id]);
        $this->order($this->customer(), '2027-01-15');
        $this->order($this->customer($other), '2027-01-15', value: 999000);
        $invoice = $this->issue($this->agreement(['model' => 'revenue_share', 'starts_on' => '2027-01-01']))['data'];

        // Hontal's internal billing: super admin only
        $this->actingAs($this->admin)->getJson('/api/v1/admin/billing/overview')->assertOk();
        foreach ([$this->owner, $dispatcher, $driver] as $u) {
            $this->actingAs($u)->getJson('/api/v1/admin/billing/overview')->assertForbidden();
            $this->actingAs($u)->postJson("/api/v1/admin/billing/invoices/{$invoice['id']}/paid", ['paid_on' => '2027-02-01'])->assertForbidden();
        }
        // Sales: owner and admin; billing: owner only; the driver: neither
        $this->actingAs($dispatcher)->getJson('/api/v1/billing/summary?month=2027-01')->assertOk()->assertJsonPath('data.totals.orders', 1);
        $this->actingAs($dispatcher)->getJson('/api/v1/billing/account')->assertForbidden();
        $this->actingAs($dispatcher)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertForbidden();
        $this->actingAs($driver)->getJson('/api/v1/billing/summary')->assertForbidden();
        $this->actingAs($driver)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertForbidden();
        // Another merchant sees none of it
        $this->actingAs($otherOwner)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertNotFound();
        $this->actingAs($otherOwner)->postJson("/api/v1/billing/invoices/{$invoice['id']}/payment", ['reference' => 'x123'])->assertNotFound();
        $this->assertSame([], $this->actingAs($otherOwner)->getJson('/api/v1/billing/account?month=2027-01')->json('data.invoices'));
        $this->actingAs($otherOwner)->getJson('/api/v1/billing/summary?month=2027-01')->assertJsonPath('data.totals.orders', 1);
        $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->assertJsonCount(1, 'data.invoices')
            ->assertJsonMissingPath('data.agreements.0.notes');
    }
}
