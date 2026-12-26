<?php

namespace Tests\Feature\Billing;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\MerchantFeature;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pricing v2 with fictional merchants: 5% of every delivery order (old and new customers alike, no baseline), what is
 * never charged, the "perlu dicek" flag, setup invoices (once or 400/300/300), the delivered / picked-up choice with its
 * log and lock, POS for merchants on the new rule only, who sees what, and the Rp20 juta flag.
 */
class PricingV2BillingTest extends TestCase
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
        $this->shop = Merchant::factory()->create(['company_name' => 'Toko Baru']);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->shop->id]);
    }

    private function customer(string $createdAt = '2026-06-01 09:00:00', ?Merchant $m = null): Customer
    {
        $c = Customer::factory()->create(['merchant_id' => ($m ?? $this->shop)->id, 'customer_name' => 'Pelanggan ' . Str::random(4),
            'phone' => '0800' . random_int(10000000, 99999999)]);
        DB::table('customers')->where('id', $c->id)->update(['created_at' => $createdAt]);

        return $c;
    }

    private function driver(?Merchant $m = null): int
    {
        return DB::table('drivers')->insertGetId(['ulid' => (string) Str::ulid(), 'merchant_id' => ($m ?? $this->shop)->id, 'driver_name' => 'Driver Demo',
            'phone' => '0811000000', 'vehicle_plate' => 'D 1234 XX', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A delivered order (by default with a driver) with raw dates; $set overrides columns (fulfilment, delivery_type, ...) */
    private function order(?Customer $c, string $day, float $value = 100000, string $status = 'delivered', array $set = [], ?Merchant $m = null): DeliveryOrder
    {
        $merchantId = $c?->merchant_id ?? ($m ?? $this->shop)->id;
        $o = DeliveryOrder::factory()->create(['merchant_id' => $merchantId, 'customer_id' => $c?->id, 'customer_phone' => $c?->phone, 'status' => 'pending', 'order_value' => $value]);
        DB::table('delivery_orders')->where('id', $o->id)->update($set + ['status' => $status, 'requested_delivery_date' => $day,
            'order_created_at' => "{$day} 07:00:00", 'delivered_at' => $status === 'delivered' ? "{$day} 11:00:00" : null,
            'driver_id' => array_key_exists('driver_id', $set) ? $set['driver_id'] : $this->driver(Merchant::find($merchantId))]);

        return $o->fresh();
    }

    private function agreement(array $data = [], ?Merchant $m = null, bool $activate = true): MerchantAgreement
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/billing/merchants/' . ($m ?? $this->shop)->id . '/agreements',
            $data + ['model' => 'revenue_share', 'starts_on' => '2027-01-01'])->assertCreated()->json('data.id');
        if ($activate) {
            $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$id}/activate")->assertOk();
        }

        return MerchantAgreement::withoutGlobalScopes()->findOrFail($id);
    }

    private function preview(MerchantAgreement $a, string $month = '2027-01'): array
    {
        return $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/agreements/{$a->id}/preview?month={$month}")->assertOk()->json('data');
    }

    private function setupInvoice(MerchantAgreement $a, ?int $installment, int $status = 201)
    {
        return $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/setup-invoices", ['installment' => $installment])->assertStatus($status);
    }

    private function at(string $when): void
    {
        $this->travelTo(CarbonImmutable::parse($when, 'Asia/Jakarta'));
    }

    // ── The calculation ──────────────────────────────────────────────────────

    public function test_a_new_agreement_counts_every_delivery_order_with_a_rp1_juta_setup_in_3_instalments(): void
    {
        $a = $this->agreement(activate: false);
        $this->assertSame(['all_delivery', 1000000, 'instalments', '5.00'], [$a->commission_basis, $a->implementation_fee, $a->setup_plan, $a->commission_rate]);
        $old = $this->agreement(['commission_basis' => 'new_customers', 'starts_on' => '2028-01-01'], activate: false);
        $this->assertSame('new_customers', $old->commission_basis);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/merchants/{$this->shop->id}")->assertOk()
            ->assertJsonPath('data.agreements.1.commission_basis', 'all_delivery')
            ->assertJsonPath('data.agreements.1.setup_invoices.0.amount', 400000);
    }

    public function test_old_and_new_customers_and_orders_without_a_customer_are_all_charged_5_percent(): void
    {
        $a = $this->agreement();
        $this->order($this->customer('2025-03-01 09:00:00'), '2027-01-10');   // a customer from long before Hontal
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-11');   // a new customer
        $this->order(null, '2027-01-12', 50000);                              // no customer on the order
        $p = $this->preview($a);
        $this->assertSame([null, 3, 250000.0, 12500, []], [$p['baseline_locked'], $p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due'], $p['excluded_by_reason']]);
        $this->assertSame((int) round(250000 * 0.05), $p['amount_due']);
    }

    public function test_delivery_fee_cancelled_pickup_counter_sales_and_kirim_are_not_charged_and_the_discount_is_taken_off(): void
    {
        $a = $this->agreement();
        $c = $this->customer();
        $pos = $this->order($c, '2027-01-10', 105000); // POS: 100.000 - 10.000 discount + 15.000 delivery fee
        DB::table('pos_transactions')->insert(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->shop->id, 'transaction_number' => 'POS-1', 'type' => 'delivery',
            'delivery_order_id' => $pos->id, 'subtotal' => 100000, 'discount' => 10000, 'delivery_fee' => 15000, 'total' => 105000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pos_transactions')->insert(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->shop->id, 'transaction_number' => 'POS-2', 'type' => 'walk_in',
            'subtotal' => 80000, 'discount' => 0, 'delivery_fee' => 0, 'total' => 80000, 'created_at' => '2027-01-10 09:00:00', 'updated_at' => now()]);
        $cancelled = $this->order($c, '2027-01-11', status: 'cancelled');
        $pickup = $this->order($c, '2027-01-12', set: ['fulfilment' => 'pickup', 'driver_id' => null]);
        $kirim = $this->order($c, '2027-01-13', set: ['delivery_type' => 'hontal_kirim']);
        $early = $this->order($c, '2027-01-02', set: ['order_created_at' => '2026-12-30 08:00:00']);
        $free = $this->order($c, '2027-01-14', 0);

        $p = $this->preview($a);
        $lines = collect($p['lines'])->keyBy('order_id');
        $this->assertSame([90000.0, 15000.0, 10000.0, true], [(float) $lines[$pos->id]['amount'], (float) $lines[$pos->id]['delivery_fee'], (float) $lines[$pos->id]['discount'], $lines[$pos->id]['included']]);
        $this->assertSame(['cancelled', 'picked_up', 'hontal_kirim', 'before_agreement', 'no_amount'],
            [$lines[$cancelled->id]['reason'], $lines[$pickup->id]['reason'], $lines[$kirim->id]['reason'], $lines[$early->id]['reason'], $lines[$free->id]['reason']]);
        $this->assertCount(6, $p['lines']); // the counter sale never becomes an order line
        $this->assertSame([1, 90000.0, 4500], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due']]);
        $this->assertEqualsCanonicalizing(['cancelled' => 1, 'picked_up' => 1, 'hontal_kirim' => 1, 'before_agreement' => 1, 'no_amount' => 1], $p['excluded_by_reason']);
    }

    public function test_a_delivered_order_without_a_driver_is_flagged_for_checking_but_still_counts(): void
    {
        $a = $this->agreement();
        $c = $this->customer();
        $withDriver = $this->order($c, '2027-01-10');
        $noDriver = $this->order($c, '2027-01-11', set: ['driver_id' => null]);
        $p = $this->preview($a);
        $lines = collect($p['lines'])->keyBy('order_id');
        $this->assertSame([false, true, true, 1, 200000.0], [$lines[$withDriver->id]['needs_check'], $lines[$noDriver->id]['needs_check'], $lines[$noDriver->id]['included'], $p['needs_check'], (float) $p['eligible_amount']]);

        $invoice = $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => '2027-01'])->assertCreated()->json('data');
        $full = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame([1, 'all_delivery', 10000], [$full['needs_check'], $full['commission_basis'], $full['amount_due']]);
        $this->assertTrue(collect($full['lines'])->firstWhere('order_id', $noDriver->id)['needs_check']);
        $this->actingAs($this->owner)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertOk()->assertJsonPath('data.needs_check', 1);
    }

    public function test_the_old_rule_is_untouched_by_pickups(): void
    {
        $a = $this->agreement(['commission_basis' => 'new_customers', 'onboarding_started_on' => '2027-01-01']);
        $this->at('2027-01-03 17:00:00');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/baseline/lock", ['acquisition_launched_on' => '2027-01-04', 'confirm' => true])->assertOk();
        $this->at('2027-02-10 10:00:00');
        $this->order($this->customer('2027-01-05 09:00:00'), '2027-01-10', set: ['fulfilment' => 'pickup', 'driver_id' => null]);
        $p = $this->preview($a);
        $this->assertSame([1, 5000, false], [$p['eligible_orders'], $p['amount_due'], array_key_exists('needs_check', $p)]);
    }

    // ── Setup invoices ───────────────────────────────────────────────────────

    public function test_setup_instalments_add_up_to_exactly_rp1_juta_and_follow_the_first_three_months(): void
    {
        $this->at('2026-12-20 10:00:00');
        $a = $this->agreement(activate: false);
        $first = $this->setupInvoice($a, 1)->json('data');                       // before the start, while still a draft
        $this->assertSame(['setup', 1, '2027-01', 400000], [$first['type'], $first['installment'], $first['period'], $first['amount_due']]);
        $this->setupInvoice($a, 1, 200)->assertJsonPath('created', false);        // a second click returns the same invoice
        $this->setupInvoice($a, 2, 422);                                          // not before activation
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/activate")->assertOk();
        $this->at('2027-01-15 10:00:00');
        $this->setupInvoice($a, 2, 422);                                          // from 1 February
        $this->at('2027-02-01 08:00:00');
        $this->assertSame(['2027-02', 300000], [$this->setupInvoice($a, 2)->json('data.period'), $this->setupInvoice($a, 2, 200)->json('data.amount_due')]);
        $this->setupInvoice($a, 3, 422);
        $this->at('2027-03-01 08:00:00');
        $this->assertSame(300000, $this->setupInvoice($a, 3)->json('data.amount_due'));
        $this->assertSame(1000000, (int) DB::table('billing_invoices')->where('agreement_id', $a->id)->where('type', 'setup')->sum('amount_due'));

        // Setup invoices are not the month's invoice: February's commission can still be issued, and the dates stay editable
        $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/merchants/{$this->shop->id}?month=2027-02")->assertOk()
            ->assertJsonPath('data.month.0.invoice', null);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => '2027-02'])->assertCreated()->assertJsonPath('data.type', 'commission');
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/billing/agreements/{$a->id}", ['setup_plan' => 'single'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/end", ['last_day' => '2027-02-28'])->assertOk();

        // The other plan, and a fee that does not divide evenly
        $other = Merchant::factory()->create();
        $single = $this->agreement(['setup_plan' => 'single'], $other);
        $this->setupInvoice($single, 1, 422);
        $this->assertSame(1000000, $this->setupInvoice($single, null)->json('data.amount_due'));
        $odd = new MerchantAgreement(['implementation_fee' => 1500001, 'setup_plan' => 'instalments', 'starts_on' => '2027-11-01']);
        $this->assertSame([[1, '2027-11', 600001], [2, '2027-12', 450000], [3, '2028-01', 450000]],
            array_map(fn ($s) => array_values($s), $odd->setupSchedule()));
    }

    // ── Delivered or picked up ───────────────────────────────────────────────

    public function test_a_fulfilment_change_is_logged_and_locked_once_the_order_is_in_an_invoice(): void
    {
        $a = $this->agreement();
        $order = $this->order($this->customer(), '2027-01-10', status: 'pending', set: ['driver_id' => null]); // not given to a driver yet
        $this->assertSame('delivery', $order->fulfilment);

        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$order->id}/fulfilment", ['fulfilment' => 'pickup'])->assertOk()
            ->assertJsonPath('data.fulfilment', 'pickup')->assertJsonPath('data.history.0.from', 'delivery')
            ->assertJsonPath('data.history.0.to', 'pickup')->assertJsonPath('data.history.0.source', 'admin')
            ->assertJsonPath('data.history.0.user', $this->owner->name);
        DB::table('delivery_orders')->where('id', $order->id)->update(['status' => 'delivered', 'delivered_at' => '2027-01-10 11:00:00']); // collected
        $this->assertSame('picked_up', collect($this->preview($a)['lines'])->firstWhere('order_id', $order->id)['reason']);
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$order->id}/fulfilment", ['fulfilment' => 'delivery'])->assertOk()->assertJsonCount(2, 'data.history');
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$order->id}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422); // finished: no more pickup

        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->shop->id]);
        $this->actingAs($driverUser)->patchJson("/api/v1/orders/{$order->id}/fulfilment", ['fulfilment' => 'pickup'])->assertForbidden();
        $kirim = $this->order($this->customer(), '2027-01-11', set: ['delivery_type' => 'hontal_kirim']);
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$kirim->id}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422);

        $pending = $this->order($this->customer(), '2027-01-12', status: 'pending', set: ['driver_id' => null]);
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$pending->id}/fulfilment", ['fulfilment' => 'pickup'])->assertOk();
        DB::table('delivery_orders')->where('id', $pending->id)->update(['status' => 'delivered', 'delivered_at' => '2027-01-12 11:00:00']);
        $invoice = $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => '2027-01'])->assertCreated()->json('data');
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$pending->id}/fulfilment", ['fulfilment' => 'delivery'])->assertStatus(422)
            ->assertJsonFragment(['fulfilment' => ["This order is in invoice {$invoice['number']}; it can no longer be changed."]]);
        $this->actingAs($this->owner)->getJson("/api/v1/orders/{$pending->id}/fulfilment")->assertJsonPath('data.locked_by_invoice', $invoice['number']);
        $this->assertSame('pickup', $pending->fresh()->fulfilment);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/invoices/{$invoice['id']}/void", ['reason' => 'Order was delivered after all'])->assertOk();
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$pending->id}/fulfilment", ['fulfilment' => 'delivery'])->assertOk();
    }

    public function test_pos_on_the_new_rule_is_delivery_only_unless_hontal_turns_on_in_store_sales(): void
    {
        $this->at('2027-01-20 10:00:00');
        $oldShop = Merchant::factory()->create(['company_name' => 'Toko Lama']);
        $oldOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $oldShop->id]);
        $this->agreement(['commission_basis' => 'new_customers'], $oldShop);
        $a = $this->agreement(); // every delivery order, from 1 Jan
        $units = [$this->owner->id => $this->eggUnit($this->owner), $oldOwner->id => $this->eggUnit($oldOwner)];

        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.pos_delivery_only', true)->assertJsonPath('data.fulfilment_choice', true);
        $this->actingAs($oldOwner)->getJson('/api/v1/features')->assertJsonPath('data.pos_delivery_only', false)->assertJsonPath('data.fulfilment_choice', false);

        $sale = fn (User $u, array $extra = []) => $this->actingAs($u)->postJson('/api/v1/pos/transactions', $extra + [
            'type' => 'delivery', 'items' => [['product_unit_id' => $units[$u->id], 'qty' => 2]], 'payment_method' => 'transfer', 'discount' => 5000,
            'delivery_fee' => 8000, 'customer_name' => 'Ibu Demo', 'customer_phone' => '081200000001', 'delivery_address' => 'Jl. Contoh 1, Bandung',
            'delivery_latitude' => -6.92, 'delivery_longitude' => 107.62]);
        $walkIn = fn (User $u) => $this->actingAs($u)->postJson('/api/v1/pos/transactions', ['type' => 'walk_in', 'payment_method' => 'cash',
            'amount_paid' => 100000, 'items' => [['product_unit_id' => $units[$u->id], 'qty' => 1]]]);

        // Every POS order is delivered (a "pickup" sent by an old screen is ignored), the address is required, and it counts for 5%
        $walkIn($this->owner)->assertStatus(422)->assertJsonValidationErrors('type');
        $sale($this->owner, ['delivery_address' => ''])->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $orderId = $sale($this->owner, ['fulfilment' => 'pickup'])->assertCreated()->json('data.delivery_order_id');
        $this->assertSame('delivery', DeliveryOrder::withoutGlobalScopes()->find($orderId)->fulfilment);
        DB::table('delivery_orders')->where('id', $orderId)->update(['status' => 'delivered', 'delivered_at' => '2027-01-20 11:00:00', 'driver_id' => $this->driver()]);
        $line = collect($this->preview($a)['lines'])->firstWhere('order_id', $orderId);
        $this->assertSame([true, 55000.0, 8000.0], [$line['included'], (float) $line['amount'], (float) $line['delivery_fee']]); // 2 x 30.000 - 5.000

        // Only Hontal can turn on in-store sales; then they are allowed and never counted
        $this->actingAs($this->owner)->patchJson("/api/v1/admin/merchants/{$this->shop->id}/features/pos_walk_in", ['enabled' => true])->assertForbidden();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/merchants/{$this->shop->id}/features/pos_walk_in", ['enabled' => true])->assertOk();
        $this->actingAs($this->owner)->getJson('/api/v1/features')->assertJsonPath('data.pos_delivery_only', false);
        $this->assertNull($walkIn($this->owner)->assertCreated()->json('data.delivery_order_id'));
        $p = $this->preview($a);
        $this->assertSame([1, 55000.0], [$p['eligible_orders'], (float) $p['eligible_amount']]);

        // The old rule: POS as before (walk-in and delivery, no switch needed)
        $this->assertNull($walkIn($oldOwner)->assertCreated()->json('data.delivery_order_id'));
        $old = $sale($oldOwner)->assertCreated()->json('data.delivery_order_id');
        $this->assertSame('delivery', DeliveryOrder::withoutGlobalScopes()->find($old)->fulfilment);

        // A chat order (or any order created without a choice) is delivered
        $chat = DeliveryOrder::factory()->create(['merchant_id' => $this->shop->id]);
        $this->assertSame('delivery', $chat->fresh()->fulfilment);
    }

    private function eggUnit(User $owner): int
    {
        foreach (['pos', 'inventory'] as $feature) {
            MerchantFeature::firstOrCreate(['merchant_id' => $owner->merchant_id, 'feature' => $feature], ['is_enabled' => true]);
        }
        $product = $this->actingAs($owner)->postJson('/api/v1/inventory/products', ['name' => 'Telur 1 kg', 'sku' => 'EGG-' . $owner->merchant_id,
            'units' => [['unit_label' => 'kg', 'conversion_to_base' => 1, 'selling_price' => 30000, 'is_default' => true]]])->assertCreated()->json('data');

        return $product['units'][0]['id'];
    }

    // ── Who sees what, and the large-account flag ────────────────────────────

    public function test_merchants_never_see_each_others_setup_invoices_or_orders(): void
    {
        $a = $this->agreement();
        $setup = $this->setupInvoice($a, 1)->json('data');
        $order = $this->order($this->customer(), '2027-01-10');
        $other = Merchant::factory()->create();
        $otherOwner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $other->id]);

        $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()
            ->assertJsonPath('data.invoices.0.type', 'setup')->assertJsonPath('data.invoices.0.installment', 1)
            ->assertJsonPath('data.agreements.0.commission_basis', 'all_delivery');
        $this->actingAs($otherOwner)->getJson("/api/v1/billing/invoices/{$setup['id']}")->assertNotFound();
        $this->assertSame([], $this->actingAs($otherOwner)->getJson('/api/v1/billing/account')->json('data.invoices'));
        $this->actingAs($otherOwner)->getJson("/api/v1/orders/{$order->id}/fulfilment")->assertStatus(404);
        $this->actingAs($otherOwner)->patchJson("/api/v1/orders/{$order->id}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(404);
        $this->actingAs($this->owner)->postJson("/api/v1/admin/billing/agreements/{$a->id}/setup-invoices", ['installment' => 2])->assertForbidden();
        $this->assertSame('delivery', $order->fresh()->fulfilment);
    }

    public function test_hontal_sees_a_flag_when_the_5_percent_basis_of_an_every_delivery_order_agreement_passes_rp20_juta(): void
    {
        // On the 5% basis: 21.000.000 products - 500.000 discount = 20.500.000 (the 1.000.000 delivery fee does not count)
        $this->agreement();
        $big = $this->order($this->customer(), '2027-01-10', 21500000);
        DB::table('pos_transactions')->insert(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->shop->id, 'transaction_number' => 'POS-9', 'type' => 'delivery',
            'delivery_order_id' => $big->id, 'subtotal' => 21000000, 'discount' => 500000, 'delivery_fee' => 1000000, 'total' => 21500000, 'created_at' => now(), 'updated_at' => now()]);

        // Order value 20.000.500 with a 1.000.000 delivery fee: 19.000.500 on the 5% basis, and pickups / Kirim never count
        $near = Merchant::factory()->create(['company_name' => 'Toko Hampir']);
        $this->agreement(m: $near);
        $n = $this->customer(m: $near);
        $o = $this->order($n, '2027-01-10', 20000500);
        DB::table('pos_transactions')->insert(['ulid' => (string) Str::ulid(), 'merchant_id' => $near->id, 'transaction_number' => 'POS-10', 'type' => 'delivery',
            'delivery_order_id' => $o->id, 'subtotal' => 19000500, 'discount' => 0, 'delivery_fee' => 1000000, 'total' => 20000500, 'created_at' => now(), 'updated_at' => now()]);
        $this->order($n, '2027-01-11', 5000000, set: ['fulfilment' => 'pickup']);
        $this->order($n, '2027-01-12', 5000000, set: ['delivery_type' => 'hontal_kirim']);

        // The old rule and no agreement: never flagged, however large
        $old = Merchant::factory()->create(['company_name' => 'Toko Aturan Lama']);
        $this->agreement(['commission_basis' => 'new_customers'], $old);
        $this->order($this->customer('2027-01-05 09:00:00', $old), '2027-01-10', 50000000);
        $none = Merchant::factory()->create(['company_name' => 'Toko Tanpa Perjanjian']);
        $this->order($this->customer(m: $none), '2027-01-10', 50000000);

        $rows = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/billing/overview?month=2027-01')->assertOk()->json('data.merchants'))->keyBy('merchant_id');
        $this->assertSame([true, 20500000.0], [$rows[$this->shop->id]['large_account'], (float) $rows[$this->shop->id]['delivery_value']]);
        $this->assertSame([false, 19000500.0], [$rows[$near->id]['large_account'], (float) $rows[$near->id]['delivery_value']]);
        $this->assertSame([false, null, false, null], [$rows[$old->id]['large_account'], $rows[$old->id]['delivery_value'], $rows[$none->id]['large_account'], $rows[$none->id]['delivery_value']]);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/merchants/{$this->shop->id}?month=2027-01")->assertJsonPath('data.large_account', true);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/merchants/{$old->id}?month=2027-01")->assertJsonPath('data.large_account', false)->assertJsonPath('data.delivery_value', null);
    }
}
