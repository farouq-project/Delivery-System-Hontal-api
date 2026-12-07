<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\OrderLineItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Product lines are stored for orders typed in New Order (the base for usual products per customer) */
class OrderLineItemsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_order_lines_are_stored_and_linked_to_the_catalogue_by_name(): void
    {
        $merchant = Merchant::factory()->create();
        $user = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $productId = DB::table('products')->insertGetId(['merchant_id' => $merchant->id, 'name' => 'Aqua Galon', 'base_unit' => 'galon', 'created_at' => now(), 'updated_at' => now()]);
        $unitId = DB::table('product_units')->insertGetId(['merchant_id' => $merchant->id, 'product_id' => $productId, 'unit_label' => 'galon', 'selling_price' => 20000, 'created_at' => now(), 'updated_at' => now()]);

        $id = $this->actingAs($user)->postJson('/api/v1/orders', [
            'customer_name' => 'Sari', 'delivery_address' => 'Jl. Contoh 1', 'delivery_latitude' => -6.9, 'delivery_longitude' => 107.6,
            'items' => [['name' => 'Aqua Galon', 'quantity' => 2], ['name' => 'Tutup galon', 'quantity' => 3]], 'order_value' => 45000,
        ])->assertCreated()->json('data.id');

        $lines = OrderLineItem::withoutGlobalScopes()->where('delivery_order_id', $id)->orderBy('position')->get();
        $this->assertSame([['Aqua Galon', 'galon', 2.0, $productId, $unitId, null], ['Tutup galon', null, 3.0, null, null, null]],
            $lines->map(fn ($l) => [$l->name, $l->unit, $l->quantity, $l->product_id, $l->product_unit_id, $l->unit_price])->all());
        $this->assertSame(['manual', 'manual'], $lines->pluck('source')->all()); // no price per product in New Order

        // Editing the products replaces the lines
        $this->actingAs($user)->putJson("/api/v1/orders/{$id}", ['items' => [['name' => 'Aqua Galon', 'quantity' => 5]]])->assertOk();
        $this->assertSame([5.0], OrderLineItem::withoutGlobalScopes()->where('delivery_order_id', $id)->pluck('quantity')->all());
    }

    public function test_orders_made_before_keep_working_without_lines(): void
    {
        $merchant = Merchant::factory()->create();
        $order = DeliveryOrder::factory()->create(['merchant_id' => $merchant->id, 'product_name' => 'Galon x2', 'cashier_name' => 'Ani', 'status' => 'delivered']);
        $user = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $this->assertSame(0, OrderLineItem::withoutGlobalScopes()->count());
        $today = $order->order_created_at->format('Y-m-d');
        $rows = $this->actingAs($user)->getJson("/api/v1/reports/product-summary?start_date={$today}&end_date={$today}")->assertOk()->json('data.rows');
        $this->assertSame([['Galon', 2]], array_map(fn ($r) => [$r['product'], (int) $r['quantity']], $rows)); // read from product_name as before
    }
}
