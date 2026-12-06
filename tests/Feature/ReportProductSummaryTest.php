<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportProductSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function dispatcher(Merchant $merchant): User
    {
        return User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
    }

    private function order(Merchant $merchant, array $attributes): DeliveryOrder
    {
        return DeliveryOrder::factory()->create($attributes + [
            'merchant_id' => $merchant->id, 'cashier_name' => 'Ani', 'status' => 'delivered',
            'product_name' => 'x', 'order_created_at' => Carbon::parse('2026-11-30 10:00'),
        ]);
    }

    private function summary(Merchant $merchant, string $start = '2026-11-30', string $end = '2026-11-30')
    {
        return $this->actingAs($this->dispatcher($merchant))
            ->getJson("/api/v1/reports/product-summary?start_date={$start}&end_date={$end}")
            ->assertOk();
    }

    public function test_it_sums_quantity_orders_and_value_per_product_sorted_by_quantity(): void
    {
        $m = Merchant::factory()->create();
        $this->order($m, ['items' => [['name' => 'Aqua Galon', 'quantity' => 2]], 'order_value' => 40000]);
        $this->order($m, ['items' => [['name' => 'aqua  galon', 'quantity' => 3]], 'order_value' => 60000]);
        $this->order($m, ['items' => [['name' => 'Elpiji 12kg', 'quantity' => 1]], 'order_value' => 200000]);
        // two products in one order: split by their prices in the one-product orders (20,000 and 200,000)
        $this->order($m, ['items' => [['name' => 'Aqua Galon', 'quantity' => 1], ['name' => 'Elpiji 12kg']], 'order_value' => 230000]);
        // a product without any price to go by: the order is not split
        $this->order($m, ['items' => [['name' => 'Aqua Galon', 'quantity' => 1], ['name' => 'Tutup Galon', 'quantity' => 4]], 'order_value' => 25000]);

        $data = $this->summary($m)->json('data');
        $pick = fn (array $row) => array_intersect_key($row, array_flip(['product', 'quantity', 'orders', 'value', 'estimated_value', 'estimated_orders', 'unsplit_orders']));

        $this->assertSame(['Aqua Galon', 'Tutup Galon', 'Elpiji 12kg'], array_column($data['rows'], 'product'));
        $this->assertEquals(['product' => 'Aqua Galon', 'quantity' => 7, 'orders' => 4, 'value' => 120909.09,
            'estimated_value' => 20909.09, 'estimated_orders' => 1, 'unsplit_orders' => 1], $pick($data['rows'][0]));
        $this->assertEquals(['product' => 'Tutup Galon', 'quantity' => 4, 'orders' => 1, 'value' => 0,
            'estimated_value' => 0, 'estimated_orders' => 0, 'unsplit_orders' => 1], $pick($data['rows'][1]));
        // a line without a quantity counts as 1
        $this->assertEquals(['product' => 'Elpiji 12kg', 'quantity' => 2, 'orders' => 2, 'value' => 409090.91,
            'estimated_value' => 209090.91, 'estimated_orders' => 1, 'unsplit_orders' => 0], $pick($data['rows'][2]));
        $this->assertEquals(['orders' => 1, 'value' => 25000], $data['unsplit']);
        $this->assertEquals(['orders' => 5, 'value' => 555000, 'estimated_value' => 230000], $data['totals']);
        // everything adds up to the value of the counted orders
        $this->assertEqualsWithDelta(555000, array_sum(array_column($data['rows'], 'value')) + $data['unsplit']['value'], 0.02);
    }

    public function test_mixed_orders_fall_back_to_catalogue_prices(): void
    {
        $m = Merchant::factory()->create();
        foreach ([['Kecap', 'botol', 10000], ['Telur Omega', 'tray', 50000]] as [$name, $unit, $price]) {
            $productId = DB::table('products')->insertGetId(['merchant_id' => $m->id, 'name' => $name, 'base_unit' => $unit, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_units')->insert(['merchant_id' => $m->id, 'product_id' => $productId, 'unit_label' => $unit, 'selling_price' => $price, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->order($m, ['items' => [['name' => 'Kecap (botol)', 'quantity' => 2], ['name' => 'Telur Omega (tray)', 'quantity' => 1]], 'order_value' => 63000]);

        $rows = collect($this->summary($m)->json('data.rows'))->keyBy('product');

        $this->assertEquals([2, 'botol', 18000, 18000], [$rows['Kecap']['quantity'], $rows['Kecap']['unit'], $rows['Kecap']['value'], $rows['Kecap']['estimated_value']]);
        $this->assertEquals(45000, $rows['Telur Omega']['value']);
    }

    public function test_it_counts_the_cashier_reports_orders_except_cancelled_and_failed(): void
    {
        $m = Merchant::factory()->create();
        foreach (['pending', 'assigned', 'in_progress', 'delivered'] as $status) {
            $this->order($m, ['status' => $status, 'items' => [['name' => 'Galon', 'quantity' => 1]], 'order_value' => 20000]);
        }
        $this->order($m, ['status' => 'cancelled', 'items' => [['name' => 'Galon', 'quantity' => 5]], 'order_value' => 100000]);
        $this->order($m, ['status' => 'failed', 'items' => [['name' => 'Galon', 'quantity' => 5]], 'order_value' => 100000]);
        $this->order($m, ['cashier_name' => null, 'items' => [['name' => 'Galon', 'quantity' => 5]], 'order_value' => 100000]);
        $this->order($m, ['order_created_at' => Carbon::parse('2026-11-29 23:30'), 'items' => [['name' => 'Galon', 'quantity' => 5]], 'order_value' => 100000]);
        $this->order($m, ['order_created_at' => Carbon::parse('2026-12-01 00:10'), 'items' => [['name' => 'Galon', 'quantity' => 5]], 'order_value' => 100000]);

        $data = $this->summary($m)->json('data');

        $this->assertEquals(4, $data['rows'][0]['quantity']);
        $this->assertEquals(['orders' => 4, 'value' => 80000, 'estimated_value' => 0], $data['totals']);
        $this->assertSame(['cancelled', 'failed'], $data['excluded_statuses']);
        $this->assertSame(2, $data['excluded_orders']);

        $this->assertEquals(14, $this->summary($m, '2026-11-29', '2026-12-01')->json('data.rows.0.quantity'));
    }

    public function test_pos_sales_use_their_line_totals_and_catalogue_names_add_up_with_them(): void
    {
        $m = Merchant::factory()->create();
        $productId = DB::table('products')->insertGetId(['merchant_id' => $m->id, 'name' => 'Telur Omega', 'base_unit' => 'kg', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_units')->insert(['merchant_id' => $m->id, 'product_id' => $productId, 'unit_label' => 'tray', 'selling_price' => 50000, 'created_at' => now(), 'updated_at' => now()]);

        $pos = $this->order($m, ['items' => [['name' => 'Telur Omega (tray)', 'quantity' => 2], ['name' => 'Beras 5kg (sak)', 'quantity' => 1]], 'order_value' => 175000]);
        $txId = DB::table('pos_transactions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $m->id, 'transaction_number' => 'POS-1', 'type' => 'delivery',
            'delivery_order_id' => $pos->id, 'subtotal' => 170000, 'delivery_fee' => 10000, 'discount' => 5000, 'total' => 175000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['Telur Omega', 'tray', 2, 100000], ['Beras 5kg', 'sak', 1, 70000]] as [$name, $unit, $qty, $subtotal]) {
            DB::table('pos_transaction_items')->insert([
                'pos_transaction_id' => $txId, 'merchant_id' => $m->id, 'name_snapshot' => $name, 'unit_label_snapshot' => $unit,
                'qty' => $qty, 'qty_base' => $qty, 'unit_price' => $subtotal / $qty, 'subtotal' => $subtotal, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // typed with the catalogue's "Product (unit)" name: same row as the POS sale
        $this->order($m, ['items' => [['name' => 'telur omega (TRAY)', 'quantity' => 1]], 'order_value' => 50000]);
        // older order without items: the product_name summary
        $this->order($m, ['items' => null, 'product_name' => 'Galon x2, Gas 3kg', 'order_value' => 45000]);

        $rows = collect($this->summary($m)->json('data.rows'))->keyBy(fn ($r) => $r['product'] . '|' . $r['unit']);

        $this->assertEquals([3, 2, 150000, 0], [$rows['Telur Omega|tray']['quantity'], $rows['Telur Omega|tray']['orders'], $rows['Telur Omega|tray']['value'], $rows['Telur Omega|tray']['unsplit_orders']]);
        $this->assertEquals(70000, $rows['Beras 5kg|sak']['value']);
        $this->assertEquals([2, 0, 1], [$rows['Galon|']['quantity'], $rows['Galon|']['value'], $rows['Galon|']['unsplit_orders']]);
        $this->assertEquals(1, $rows['Gas 3kg|']['quantity']);
        // the POS fee minus discount (+5,000) and the two-product order (45,000) are not split per product
        $this->assertEquals(['orders' => 2, 'value' => 50000], $this->summary($m)->json('data.unsplit'));
        $this->assertEquals(['orders' => 3, 'value' => 270000, 'estimated_value' => 0], $this->summary($m)->json('data.totals'));
    }

    public function test_it_only_counts_the_merchants_own_orders(): void
    {
        $mine   = Merchant::factory()->create();
        $theirs = Merchant::factory()->create();
        $this->order($mine, ['items' => [['name' => 'Galon', 'quantity' => 1]], 'order_value' => 20000]);
        $this->order($theirs, ['items' => [['name' => 'Galon', 'quantity' => 9]], 'order_value' => 180000]);
        $this->order($theirs, ['status' => 'cancelled', 'items' => [['name' => 'Galon', 'quantity' => 9]], 'order_value' => 180000]);

        $data = $this->summary($mine)->json('data');

        $this->assertCount(1, $data['rows']);
        $this->assertEquals(1, $data['rows'][0]['quantity']);
        $this->assertEquals(['orders' => 1, 'value' => 20000, 'estimated_value' => 0], $data['totals']);
        $this->assertSame(0, $data['excluded_orders']);
    }
}
