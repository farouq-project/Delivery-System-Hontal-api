<?php

namespace Tests\Feature\Pos;

use App\Models\DeliveryOrder;
use App\Models\Depot;
use App\Models\HontalKirimCredit;
use App\Models\Merchant;
use App\Models\MerchantFeature;
use App\Models\MerchantPaymentMethod;
use App\Models\PosTransaction;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosTransactionTest extends TestCase
{
    use RefreshDatabase, IgnoresSqliteCheckConstraints {
        IgnoresSqliteCheckConstraints::beforeRefreshingDatabase insteadof RefreshDatabase;
    }

    // Inside the Kirim service area (Bandung) — coordinates are always passed so tests never geocode.
    private const LAT = -6.9200;
    private const LNG = 107.6200;

    private function merchant(array $features = ['pos', 'inventory']): Merchant
    {
        $merchant = Merchant::factory()->create();
        foreach ($features as $feature) {
            MerchantFeature::create(['merchant_id' => $merchant->id, 'feature' => $feature, 'is_enabled' => true]);
        }
        return $merchant;
    }

    private function user(Merchant $merchant, string $role = 'merchant_owner'): User
    {
        return User::factory()->create(['merchant_id' => $merchant->id, 'role' => $role]);
    }

    /** Egg Omega (pcs Rp2.000, tray = 30 pcs Rp58.000) with 100 trays in stock at Rp45.000/tray. */
    private function eggOmegaWithStock(User $owner, float $trays = 100): array
    {
        $product = $this->actingAs($owner)->postJson('/api/v1/inventory/products', [
            'name'  => 'Telur Omega',
            'sku'   => 'EGG-OMEGA-' . $owner->merchant_id,
            'units' => [
                ['unit_label' => 'pcs',  'conversion_to_base' => 1,  'selling_price' => 2000],
                ['unit_label' => 'tray', 'conversion_to_base' => 30, 'selling_price' => 58000, 'is_default' => true],
            ],
        ])->assertStatus(201)->json('data');

        if ($trays > 0) {
            $this->actingAs($owner)->postJson('/api/v1/inventory/stock-in', [
                'product_id'      => $product['id'],
                'product_unit_id' => $this->unitId($product, 'tray'),
                'qty'             => $trays,
                'unit_cost'       => 45000,
            ])->assertStatus(201);
        }

        return $product;
    }

    private function unitId(array $product, string $label): int
    {
        return collect($product['units'])->firstWhere('unit_label', $label)['id'];
    }

    private function sell(User $user, array $payload)
    {
        return $this->actingAs($user)->postJson('/api/v1/pos/transactions', $payload);
    }

    private function stockOf(int $productId): float
    {
        return (float) Product::withoutGlobalScopes()->find($productId)->stock_qty;
    }

    private function deliveryPayload(array $product, array $overrides = []): array
    {
        return array_merge([
            'type'               => 'delivery',
            'items'              => [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 2]],
            'payment_method'     => 'transfer',
            'customer_name'      => 'Bu Sari',
            'customer_phone'     => '081234567890',
            'delivery_address'   => 'Jl. Dago No. 10, Bandung',
            'delivery_latitude'  => self::LAT,
            'delivery_longitude' => self::LNG,
        ], $overrides);
    }

    // ── Brief §28 — the critical end-to-end scenario ─────────────────────────

    public function test_critical_walk_in_scenario_totals_change_stock_and_history(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner, 100);
        $tray    = $this->unitId($product, 'tray');

        $response = $this->sell($owner, [
            'type'           => 'walk_in',
            'payment_method' => 'cash',
            'amount_paid'    => 120000,
            'items'          => [['product_unit_id' => $tray, 'qty' => 2]],
        ])->assertStatus(201);

        $tx = $response->json('data');
        $this->assertSame('walk_in', $tx['type']);
        $this->assertEquals(116000, (float) $tx['subtotal']);
        $this->assertEquals(116000, (float) $tx['total']);
        $this->assertEquals(120000, (float) $tx['amount_paid']);
        $this->assertEquals(4000, (float) $tx['change_amount']);
        $this->assertNull($tx['delivery_order_id']);
        $this->assertMatchesRegularExpression('/^POS-\d{8}-0001$/', $tx['transaction_number']);

        $this->assertCount(1, $tx['items']);
        $this->assertSame('tray', $tx['items'][0]['unit_label_snapshot']);
        $this->assertEquals(2, (float) $tx['items'][0]['qty']);
        $this->assertEquals(58000, (float) $tx['items'][0]['unit_price']);
        $this->assertEquals(45000, (float) $tx['items'][0]['unit_cost']);
        $this->assertEquals(116000, (float) $tx['items'][0]['subtotal']);

        // Stock: 100 trays - 2 trays = 98 trays = 2940 pcs
        $this->assertEquals(2940, $this->stockOf($product['id']));

        $movement = StockMovement::withoutGlobalScopes()->where('type', 'sale')->sole();
        $this->assertEquals(-60, (float) $movement->qty_base);
        $this->assertEquals(2, (float) $movement->qty);
        $this->assertSame('tray', $movement->unit_label);
        $this->assertSame('pos_transaction', $movement->reference_type);
        $this->assertSame($tx['id'], $movement->reference_id);

        // Changing the current price later must not rewrite the recorded sale.
        ProductUnit::withoutGlobalScopes()->find($tray)->update(['selling_price' => 62000]);

        $shown = $this->actingAs($owner)->getJson("/api/v1/pos/transactions/{$tx['id']}")->assertOk()->json('data');
        $this->assertEquals(58000, (float) $shown['items'][0]['unit_price']);
        $this->assertEquals(116000, (float) $shown['total']);
    }

    // ── Walk-in ────────────────────────────────────────────────────────────────

    public function test_walk_in_never_creates_a_delivery_order(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'qris',
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 5]],
            // Delivery fields sent by mistake must be ignored for a walk-in.
            'customer_name' => 'Ignored', 'delivery_address' => 'Ignored', 'delivery_fee' => 10000,
        ])->assertStatus(201)
            ->assertJsonPath('data.delivery_order_id', null)
            ->assertJsonPath('data.customer_name', null);

        $this->assertSame(0, DeliveryOrder::withoutGlobalScopes()->count());
        $this->assertEquals(0, (float) PosTransaction::withoutGlobalScopes()->sole()->delivery_fee);
    }

    public function test_walk_in_cash_requires_enough_money(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);
        $item    = [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 2]];

        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'cash', 'items' => $item])
            ->assertStatus(422)->assertJsonValidationErrors('amount_paid');

        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'cash', 'amount_paid' => 100000, 'items' => $item])
            ->assertStatus(422)->assertJsonValidationErrors('amount_paid');

        // A rejected sale must leave stock and the ledger untouched.
        $this->assertEquals(3000, $this->stockOf($product['id']));
        $this->assertSame(0, PosTransaction::withoutGlobalScopes()->count());
    }

    public function test_walk_in_non_cash_is_paid_exactly(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 1]],
        ])->assertStatus(201)
            ->assertJsonPath('data.amount_paid', '58000.00')
            ->assertJsonPath('data.change_amount', '0.00');
    }

    public function test_price_always_comes_from_the_server(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $tx = $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 1, 'unit_price' => 1, 'price' => 1]],
            'total' => 1, 'subtotal' => 1,
        ])->assertStatus(201)->json('data');

        $this->assertEquals(58000, (float) $tx['total']);
    }

    public function test_multiple_units_and_discount(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $tx = $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'cash', 'amount_paid' => 200000, 'discount' => 6000,
            'items' => [
                ['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 2], // 116.000
                ['product_unit_id' => $this->unitId($product, 'pcs'),  'qty' => 10], //  20.000
            ],
        ])->assertStatus(201)->json('data');

        $this->assertEquals(136000, (float) $tx['subtotal']);
        $this->assertEquals(6000, (float) $tx['discount']);
        $this->assertEquals(130000, (float) $tx['total']);
        $this->assertEquals(70000, (float) $tx['change_amount']);
        $this->assertEquals(3000 - 60 - 10, $this->stockOf($product['id']));
    }

    public function test_discount_cannot_exceed_subtotal(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'transfer', 'discount' => 999999,
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('discount');
    }

    public function test_inactive_product_or_unit_cannot_be_sold(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);
        $pcs     = $this->unitId($product, 'pcs');

        ProductUnit::withoutGlobalScopes()->find($pcs)->update(['is_active' => false]);
        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $pcs, 'qty' => 1]]])->assertStatus(422);

        Product::withoutGlobalScopes()->find($product['id'])->update(['is_active' => false]);
        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 1]]])->assertStatus(422);
    }

    public function test_selling_beyond_stock_is_allowed_but_warns(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner, 1); // 30 pcs

        $response = $this->sell($owner, [
            'type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'tray'), 'qty' => 2]],
        ])->assertStatus(201);

        $this->assertEquals(-30, $this->stockOf($product['id']));
        $this->assertCount(1, $response->json('warnings'));
        $this->assertEquals(-30, $response->json('warnings.0.stock_after'));
    }

    public function test_payment_method_must_be_enabled_for_the_merchant(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmegaWithStock($owner);
        MerchantPaymentMethod::create(['merchant_id' => $merchant->id, 'method_key' => 'cash', 'label' => 'Tunai', 'is_enabled' => true]);

        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'qris',
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');
    }

    public function test_transaction_numbers_increment_per_merchant(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);
        $sale    = ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 1]]];

        $first  = $this->sell($owner, $sale)->json('data.transaction_number');
        $second = $this->sell($owner, $sale)->json('data.transaction_number');

        $this->assertStringEndsWith('-0001', $first);
        $this->assertStringEndsWith('-0002', $second);
    }

    // ── Delivery (Sistem) ─────────────────────────────────────────────────────

    public function test_sistem_delivery_creates_a_normal_pending_order_for_dispatch(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $tx = $this->sell($owner, $this->deliveryPayload($product, [
            'delivery_fee' => 10000, 'discount' => 6000, 'cashier_name' => 'Rina',
            'delivery_notes' => 'Pagar hijau',
        ]))->assertStatus(201)->json('data');

        $this->assertSame('delivery', $tx['type']);
        $this->assertEquals(120000, (float) $tx['total']); // 116.000 - 6.000 + 10.000
        $this->assertNull($tx['amount_paid'], 'no amount entered = collected on delivery');

        $order = DeliveryOrder::withoutGlobalScopes()->findOrFail($tx['delivery_order_id']);
        $this->assertSame('pending', $order->status);
        $this->assertSame('merchant_managed', $order->delivery_type);
        $this->assertMatchesRegularExpression('/^ORD-\d{8}-0001$/', $order->order_number);
        $this->assertNull($order->driver_id);
        $this->assertEquals(120000, (float) $order->order_value);
        $this->assertSame('Bu Sari', $order->customer_name);
        $this->assertSame('Jl. Dago No. 10, Bandung', $order->delivery_address);
        $this->assertSame('Telur Omega (tray) x2', $order->product_name);
        $this->assertSame([['name' => 'Telur Omega (tray)', 'quantity' => 2]], $order->items);
        $this->assertSame('transfer', $order->payment_method);
        $this->assertSame('Rina', $order->cashier_name);
        $this->assertEquals(2940, $this->stockOf($product['id']));
        // the product line with the price at sale time
        $line = \App\Models\OrderLineItem::withoutGlobalScopes()->where('delivery_order_id', $order->id)->sole();
        $this->assertSame(['Telur Omega', 'tray', 2.0, 58000.0, 116000.0, 'pos', $product['id']],
            [$line->name, $line->unit, $line->quantity, $line->unit_price, $line->line_total, $line->source, $line->product_id]);
    }

    public function test_delivery_requires_customer_and_address(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $this->sell($owner, $this->deliveryPayload($product, ['customer_name' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('customer_name');
        $this->sell($owner, $this->deliveryPayload($product, ['delivery_address' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('delivery_address');

        $this->assertSame(0, DeliveryOrder::withoutGlobalScopes()->count());
        $this->assertEquals(3000, $this->stockOf($product['id']));
    }

    public function test_delivery_with_cash_paid_up_front_records_change(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        $this->sell($owner, $this->deliveryPayload($product, ['payment_method' => 'cash', 'amount_paid' => 150000]))
            ->assertStatus(201)
            ->assertJsonPath('data.change_amount', '34000.00');
    }

    public function test_payment_method_outside_order_enum_is_kept_on_pos_but_not_on_order(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmegaWithStock($owner);
        MerchantPaymentMethod::create(['merchant_id' => $merchant->id, 'method_key' => 'edc', 'label' => 'EDC', 'is_enabled' => true]);

        $tx = $this->sell($owner, $this->deliveryPayload($product, ['payment_method' => 'edc']))
            ->assertStatus(201)->json('data');

        $this->assertSame('edc', $tx['payment_method']);
        $this->assertNull(DeliveryOrder::withoutGlobalScopes()->find($tx['delivery_order_id'])->payment_method);
    }

    public function test_customer_from_another_merchant_is_rejected(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);
        $foreign = \App\Models\Customer::factory()->create(['merchant_id' => $this->merchant()->id]);

        $this->sell($owner, $this->deliveryPayload($product, ['customer_id' => $foreign->id]))
            ->assertStatus(422)->assertJsonValidationErrors('customer_id');
    }

    // ── Delivery (Kirim) ──────────────────────────────────────────────────────

    private function kirimReady(Merchant $merchant): Depot
    {
        MerchantFeature::create(['merchant_id' => $merchant->id, 'feature' => 'hontal_kirim', 'is_enabled' => true]);
        HontalKirimCredit::create(['merchant_id' => $merchant->id, 'balance_idr' => 100000]);

        return Depot::create([
            'merchant_id' => $merchant->id, 'name' => 'Gudang Utama', 'address' => 'Jl. Soekarno Hatta',
            'latitude' => -6.94, 'longitude' => 107.63, 'is_active' => true,
        ]);
    }

    public function test_kirim_delivery_creates_a_kirim_order_in_the_open_batch(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmegaWithStock($owner);
        $depot    = $this->kirimReady($merchant);

        $tx = $this->sell($owner, $this->deliveryPayload($product, [
            'delivery_type' => 'hontal_kirim', 'depot_id' => $depot->id,
        ]))->assertStatus(201)->json('data');

        $order = DeliveryOrder::withoutGlobalScopes()->findOrFail($tx['delivery_order_id']);
        $this->assertSame('hontal_kirim', $order->delivery_type);
        $this->assertSame($depot->id, $order->depot_id);
        $this->assertNotNull($order->batch_id);
        $this->assertSame('pending', $order->status);
        $this->assertMatchesRegularExpression('/^KRM-\d{8}-0001$/', $order->order_number);
        $this->assertEquals(2940, $this->stockOf($product['id']));
    }

    public function test_kirim_delivery_is_refused_for_kasir(): void
    {
        $merchant = $this->merchant();
        $product  = $this->eggOmegaWithStock($this->user($merchant));
        $depot    = $this->kirimReady($merchant);

        $this->sell($this->user($merchant, 'kasir'), $this->deliveryPayload($product, [
            'delivery_type' => 'hontal_kirim', 'depot_id' => $depot->id,
        ]))->assertStatus(403);

        $this->assertSame(0, DeliveryOrder::withoutGlobalScopes()->count());
        $this->assertEquals(3000, $this->stockOf($product['id']));
    }

    public function test_kirim_delivery_requires_the_kirim_feature_depot_and_service_area(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmegaWithStock($owner);

        $this->sell($owner, $this->deliveryPayload($product, ['delivery_type' => 'hontal_kirim']))
            ->assertStatus(403);

        $depot = $this->kirimReady($merchant);

        $this->sell($owner, $this->deliveryPayload($product, ['delivery_type' => 'hontal_kirim']))
            ->assertStatus(422)->assertJsonValidationErrors('depot_id');

        $this->sell($owner, $this->deliveryPayload($product, [
            'delivery_type' => 'hontal_kirim', 'depot_id' => $depot->id,
            'delivery_latitude' => -6.2088, 'delivery_longitude' => 106.8456, // Jakarta
        ]))->assertStatus(422)->assertJsonValidationErrors('delivery_address');

        $this->assertSame(0, DeliveryOrder::withoutGlobalScopes()->count());
    }

    public function test_kasir_can_sell_walk_in_and_sistem_delivery(): void
    {
        $merchant = $this->merchant();
        $product  = $this->eggOmegaWithStock($this->user($merchant));
        $kasir    = $this->user($merchant, 'kasir');

        $this->sell($kasir, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 1]]])->assertStatus(201);
        $this->sell($kasir, $this->deliveryPayload($product))->assertStatus(201);
    }

    // ── Access & isolation ────────────────────────────────────────────────────

    public function test_pos_requires_the_pos_feature_flag(): void
    {
        $owner = $this->user($this->merchant(['inventory']));

        $this->actingAs($owner)->getJson('/api/v1/pos/products')
            ->assertStatus(403)->assertJsonPath('code', 'feature_disabled');
        $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'cash', 'items' => []])->assertStatus(403);
    }

    public function test_dispatcher_and_driver_cannot_use_pos(): void
    {
        $merchant = $this->merchant();

        $this->actingAs($this->user($merchant, 'dispatcher'))->getJson('/api/v1/pos/products')->assertStatus(403);
        $this->actingAs($this->user($merchant, 'driver'))->getJson('/api/v1/pos/products')->assertStatus(403);
    }

    public function test_merchant_cannot_sell_or_view_another_merchants_goods(): void
    {
        $ownerA   = $this->user($this->merchant());
        $ownerB   = $this->user($this->merchant());
        $productA = $this->eggOmegaWithStock($ownerA);

        $txA = $this->sell($ownerA, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($productA, 'pcs'), 'qty' => 1]]])->json('data');

        // B tries to sell A's unit
        $this->sell($ownerB, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($productA, 'tray'), 'qty' => 1]]])->assertStatus(422);

        $this->actingAs($ownerB)->getJson("/api/v1/pos/transactions/{$txA['id']}")->assertStatus(404);
        $this->assertCount(0, $this->actingAs($ownerB)->getJson('/api/v1/pos/transactions')->json('data'));
        $this->assertCount(0, $this->actingAs($ownerB)->getJson('/api/v1/pos/products')->json('data'));

        $this->assertEquals(2999, $this->stockOf($productA['id']));
    }

    public function test_pos_product_search_puts_exact_code_match_first(): void
    {
        $owner = $this->user($this->merchant());
        $this->eggOmegaWithStock($owner);
        $this->actingAs($owner)->postJson('/api/v1/inventory/products', [
            'name' => 'Telur Omega Jumbo', 'barcode' => 'OMEGA',
            'units' => [['unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 2500]],
        ])->assertStatus(201);

        $results = $this->actingAs($owner)->getJson('/api/v1/pos/products?search=OMEGA')->json('data');
        $this->assertSame('Telur Omega Jumbo', $results[0]['name']);
        $this->assertCount(2, $results);
    }

    public function test_receipt_includes_merchant_details(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmegaWithStock($owner);

        $tx = $this->sell($owner, ['type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $this->unitId($product, 'pcs'), 'qty' => 1]]])->json('data');

        $this->actingAs($owner)->getJson("/api/v1/pos/transactions/{$tx['id']}")
            ->assertOk()
            ->assertJsonPath('data.receipt.merchant_name', $merchant->company_name)
            ->assertJsonPath('data.receipt.invoice_prefix', 'INV-')
            ->assertJsonPath('data.items.0.name_snapshot', 'Telur Omega');
    }

    // ── Regression: existing order entry points are untouched ─────────────────

    public function test_new_order_still_works_and_shares_the_order_number_sequence(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmegaWithStock($owner);

        // Existing New Order endpoint, exactly as the frozen order form calls it.
        $this->actingAs($owner)->postJson('/api/v1/orders', [
            'customer_name'      => 'Pak Budi',
            'delivery_address'   => 'Jl. Riau 5',
            'delivery_latitude'  => self::LAT,
            'delivery_longitude' => self::LNG,
            'items'              => [['name' => 'Telur', 'quantity' => 3]],
            'order_value'        => 90000,
            'payment_method'     => 'cash',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.product_name', 'Telur x3');

        $tx = $this->sell($owner, $this->deliveryPayload($product))->assertStatus(201)->json('data');

        $numbers = DeliveryOrder::withoutGlobalScopes()->orderBy('id')->pluck('order_number')->all();
        $this->assertStringEndsWith('-0001', $numbers[0]);
        $this->assertStringEndsWith('-0002', $numbers[1], 'POS continues the New Order sequence, never reusing a number');
        $this->assertSame($numbers[1], DeliveryOrder::withoutGlobalScopes()->find($tx['delivery_order_id'])->order_number);

        // New Order does not touch inventory.
        $this->assertEquals(2940, $this->stockOf($product['id']));
    }

    public function test_existing_kirim_order_endpoint_still_works(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $depot    = $this->kirimReady($merchant);

        $this->actingAs($owner)->postJson('/api/v1/kirim/orders', [
            'depot_id'           => $depot->id,
            'customer_name'      => 'Bu Ani',
            'delivery_address'   => 'Jl. Setiabudi',
            'delivery_latitude'  => self::LAT,
            'delivery_longitude' => self::LNG,
            'product_name'       => 'Telur 2 tray',
        ])->assertStatus(201)->assertJsonPath('data.delivery_type', 'hontal_kirim');
    }

    public function test_features_endpoint_reports_pos_and_inventory_without_changing_existing_keys(): void
    {
        $owner = $this->user($this->merchant(['pos']));

        $this->actingAs($owner)->getJson('/api/v1/features')
            ->assertOk()
            ->assertJsonPath('data.pos', true)
            ->assertJsonPath('data.inventory', false)
            ->assertJsonPath('data.customer_domain', false)
            ->assertJsonPath('data.business_intelligence', false);
    }

    public function test_admin_can_enable_pos_and_inventory_features(): void
    {
        $merchant = $this->merchant([]);
        $admin    = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);

        foreach (['pos', 'inventory'] as $feature) {
            $this->actingAs($admin)->patchJson("/api/v1/admin/merchants/{$merchant->id}/features/{$feature}", [
                'enabled' => true,
            ])->assertOk();
        }

        $this->assertTrue(MerchantFeature::where('merchant_id', $merchant->id)->where('feature', 'pos')->value('is_enabled'));
        $this->assertTrue(MerchantFeature::where('merchant_id', $merchant->id)->where('feature', 'inventory')->value('is_enabled'));
    }
}
