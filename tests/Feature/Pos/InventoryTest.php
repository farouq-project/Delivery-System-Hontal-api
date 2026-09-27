<?php

namespace Tests\Feature\Pos;

use App\Models\Merchant;
use App\Models\MerchantFeature;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase, IgnoresSqliteCheckConstraints {
        IgnoresSqliteCheckConstraints::beforeRefreshingDatabase insteadof RefreshDatabase;
    }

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

    /** Egg Omega: base pcs @ Rp2.000, tray = 30 pcs @ Rp58.000. */
    private function eggOmega(User $owner, array $overrides = []): array
    {
        return $this->actingAs($owner)->postJson('/api/v1/inventory/products', array_merge([
            'name'    => 'Telur Omega',
            'sku'     => 'EGG-OMEGA',
            'barcode' => '8990000000011',
            'units'   => [
                ['unit_label' => 'pcs',  'conversion_to_base' => 1,  'selling_price' => 2000],
                ['unit_label' => 'tray', 'conversion_to_base' => 30, 'selling_price' => 58000, 'is_default' => true],
            ],
        ], $overrides))->assertStatus(201)->json('data');
    }

    private function unit(array $product, string $label): array
    {
        return collect($product['units'])->firstWhere('unit_label', $label);
    }

    private function stockIn(User $owner, array $product, string $unit, float $qty, ?float $cost = null)
    {
        return $this->actingAs($owner)->postJson('/api/v1/inventory/stock-in', [
            'product_id'      => $product['id'],
            'product_unit_id' => $this->unit($product, $unit)['id'],
            'qty'             => $qty,
            'unit_cost'       => $cost,
        ]);
    }

    private function assertLedgerMatchesCache(int $productId): void
    {
        $product = Product::withoutGlobalScopes()->find($productId);
        $ledger  = (float) StockMovement::withoutGlobalScopes()->where('product_id', $productId)->sum('qty_base');
        $this->assertEqualsWithDelta($ledger, (float) $product->stock_qty, 0.0001, 'stock_qty cache drifted from the ledger');
    }

    // ── Access control ────────────────────────────────────────────────────────

    public function test_inventory_is_blocked_when_feature_flag_is_off(): void
    {
        $owner = $this->user($this->merchant([]));

        $this->actingAs($owner)->getJson('/api/v1/inventory/products')
            ->assertStatus(403)
            ->assertJsonPath('code', 'feature_disabled');
    }

    public function test_user_without_merchant_is_blocked(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);

        $this->actingAs($admin)->getJson('/api/v1/inventory/products')->assertStatus(403);
    }

    public function test_kasir_can_read_but_not_write_inventory(): void
    {
        $merchant = $this->merchant();
        $product  = $this->eggOmega($this->user($merchant));
        $kasir    = $this->user($merchant, 'kasir');

        $this->actingAs($kasir)->getJson('/api/v1/inventory/products')->assertOk();
        $this->actingAs($kasir)->getJson('/api/v1/inventory/movements')->assertOk();

        $this->actingAs($kasir)->postJson('/api/v1/inventory/products', ['name' => 'X', 'units' => []])->assertStatus(403);
        $this->actingAs($kasir)->postJson('/api/v1/inventory/stock-in', [
            'product_id' => $product['id'], 'product_unit_id' => $this->unit($product, 'tray')['id'], 'qty' => 1,
        ])->assertStatus(403);
        $this->actingAs($kasir)->deleteJson("/api/v1/inventory/products/{$product['id']}")->assertStatus(403);
    }

    public function test_driver_and_dispatcher_cannot_access_inventory(): void
    {
        $merchant = $this->merchant();

        $this->actingAs($this->user($merchant, 'driver'))->getJson('/api/v1/inventory/products')->assertStatus(403);
        $this->actingAs($this->user($merchant, 'dispatcher'))->getJson('/api/v1/inventory/products')->assertStatus(403);
    }

    // ── Product CRUD ─────────────────────────────────────────────────────────

    public function test_create_product_with_multiple_units(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);

        $this->assertSame('pcs', $product['base_unit']);
        $this->assertCount(2, $product['units']);
        $this->assertEquals(58000, (float) $this->unit($product, 'tray')['selling_price']);
        $this->assertEquals(30, (float) $this->unit($product, 'tray')['conversion_to_base']);
        $this->assertTrue($this->unit($product, 'tray')['is_default']);
        $this->assertFalse($this->unit($product, 'pcs')['is_default']);
    }

    public function test_product_requires_exactly_one_base_unit(): void
    {
        $owner = $this->user($this->merchant());

        $this->actingAs($owner)->postJson('/api/v1/inventory/products', [
            'name'  => 'No base',
            'units' => [['unit_label' => 'tray', 'conversion_to_base' => 30, 'selling_price' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('units');

        $this->actingAs($owner)->postJson('/api/v1/inventory/products', [
            'name'  => 'Two bases',
            'units' => [
                ['unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 1],
                ['unit_label' => 'btr', 'conversion_to_base' => 1, 'selling_price' => 1],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('units');
    }

    public function test_duplicate_unit_labels_are_rejected(): void
    {
        $owner = $this->user($this->merchant());

        $this->actingAs($owner)->postJson('/api/v1/inventory/products', [
            'name'  => 'Dup',
            'units' => [
                ['unit_label' => 'pcs', 'conversion_to_base' => 1,  'selling_price' => 1],
                ['unit_label' => 'PCS', 'conversion_to_base' => 10, 'selling_price' => 1],
            ],
        ])->assertStatus(422);
    }

    public function test_sku_is_unique_per_merchant_but_not_across_merchants(): void
    {
        $ownerA = $this->user($this->merchant());
        $ownerB = $this->user($this->merchant());

        $this->eggOmega($ownerA);

        $this->actingAs($ownerA)->postJson('/api/v1/inventory/products', [
            'name' => 'Other', 'sku' => 'EGG-OMEGA',
            'units' => [['unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('sku');

        $this->eggOmega($ownerB); // same sku + barcode in another merchant is fine
    }

    public function test_update_product_syncs_units(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);
        $pcs     = $this->unit($product, 'pcs');
        $tray    = $this->unit($product, 'tray');

        $updated = $this->actingAs($owner)->putJson("/api/v1/inventory/products/{$product['id']}", [
            'name'  => 'Telur Omega Premium',
            'sku'   => 'EGG-OMEGA',
            'units' => [
                ['id' => $pcs['id'],  'unit_label' => 'pcs',  'conversion_to_base' => 1,   'selling_price' => 2100],
                ['id' => $tray['id'], 'unit_label' => 'tray', 'conversion_to_base' => 30,  'selling_price' => 60000, 'is_default' => true],
                ['unit_label' => 'box', 'conversion_to_base' => 300, 'selling_price' => 590000],
            ],
        ])->assertOk()->json('data');

        $this->assertSame('Telur Omega Premium', $updated['name']);
        $this->assertCount(3, $updated['units']);
        $this->assertEquals(60000, (float) $this->unit($updated, 'tray')['selling_price']);
        $this->assertEquals(300, (float) $this->unit($updated, 'box')['conversion_to_base']);
        $this->assertSame($tray['id'], $this->unit($updated, 'tray')['id'], 'existing unit must be updated in place');
    }

    public function test_removed_unit_is_deleted_when_unused_and_deactivated_when_used(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmega($owner);
        $pcs      = $this->unit($product, 'pcs');
        $tray     = $this->unit($product, 'tray');

        // Tray gets history via a stock-in; pcs remains unused.
        $this->stockIn($owner, $product, 'tray', 5)->assertStatus(201);

        $this->actingAs($owner)->putJson("/api/v1/inventory/products/{$product['id']}", [
            'name'  => 'Telur Omega',
            'units' => [['id' => $pcs['id'], 'unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 2000]],
        ])->assertOk();

        $this->assertNotNull(ProductUnit::withoutGlobalScopes()->find($tray['id']), 'used unit must be kept');
        $this->assertFalse(ProductUnit::withoutGlobalScopes()->find($tray['id'])->is_active);
    }

    public function test_base_unit_cannot_be_switched_after_stock_history(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);
        $this->stockIn($owner, $product, 'tray', 1)->assertStatus(201);

        $tray = $this->unit($product, 'tray');

        $this->actingAs($owner)->putJson("/api/v1/inventory/products/{$product['id']}", [
            'name'  => 'Telur Omega',
            'units' => [['id' => $tray['id'], 'unit_label' => 'tray', 'conversion_to_base' => 1, 'selling_price' => 58000]],
        ])->assertStatus(422)->assertJsonValidationErrors('units');
    }

    public function test_delete_removes_product_without_history(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);

        $this->actingAs($owner)->deleteJson("/api/v1/inventory/products/{$product['id']}")
            ->assertOk()->assertJsonPath('data.deleted', true);

        $this->assertNull(Product::withoutGlobalScopes()->find($product['id']));
        $this->assertSame(0, ProductUnit::withoutGlobalScopes()->where('product_id', $product['id'])->count());
    }

    public function test_delete_archives_product_with_history_and_keeps_ledger(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);
        $this->stockIn($owner, $product, 'tray', 10, 45000)->assertStatus(201);

        $this->actingAs($owner)->deleteJson("/api/v1/inventory/products/{$product['id']}")
            ->assertOk()->assertJsonPath('data.archived', true);

        $archived = Product::withoutGlobalScopes()->find($product['id']);
        $this->assertNotNull($archived);
        $this->assertFalse($archived->is_active);
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('product_id', $product['id'])->count());
    }

    public function test_bulk_actions_apply_only_to_own_merchant_products(): void
    {
        $ownerA = $this->user($this->merchant());
        $ownerB = $this->user($this->merchant());
        $a1 = $this->eggOmega($ownerA);
        $a2 = $this->eggOmega($ownerA, ['name' => 'Telur Biasa', 'sku' => 'EGG-2', 'barcode' => '2']);
        $b1 = $this->eggOmega($ownerB);

        $this->actingAs($ownerA)->postJson('/api/v1/inventory/products/bulk', [
            'action' => 'deactivate', 'ids' => [$a1['id'], $a2['id'], $b1['id']],
        ])->assertOk()->assertJsonPath('data.updated', 2);

        $this->assertFalse(Product::withoutGlobalScopes()->find($a1['id'])->is_active);
        $this->assertTrue(Product::withoutGlobalScopes()->find($b1['id'])->is_active, 'other merchant untouched');

        $this->actingAs($ownerA)->postJson('/api/v1/inventory/products/bulk', [
            'action' => 'activate', 'ids' => [$a1['id']],
        ])->assertOk();
        $this->assertTrue(Product::withoutGlobalScopes()->find($a1['id'])->is_active);

        $this->stockIn($ownerA, $a1, 'tray', 1)->assertStatus(201);
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/products/bulk', [
            'action' => 'delete', 'ids' => [$a1['id'], $a2['id']],
        ])->assertOk()->assertJsonPath('data.archived', 1)->assertJsonPath('data.deleted', 1);
    }

    // ── Listing: search, sort, filter ──────────────────────────────────────────

    public function test_list_search_sort_and_status_filter(): void
    {
        $owner = $this->user($this->merchant());
        $this->eggOmega($owner); // Telur Omega, tray default 58000
        $b = $this->eggOmega($owner, ['name' => 'Air Mineral', 'sku' => 'AIR-1', 'barcode' => '111',
            'units' => [['unit_label' => 'btl', 'conversion_to_base' => 1, 'selling_price' => 5000]]]);
        $this->eggOmega($owner, ['name' => 'Beras 5kg', 'sku' => 'BRS-5', 'barcode' => '222', 'is_active' => false,
            'units' => [['unit_label' => 'sak', 'conversion_to_base' => 1, 'selling_price' => 75000]]]);
        $this->stockIn($owner, $b, 'btl', 50)->assertStatus(201);

        $names = fn ($res) => collect($res->json('data'))->pluck('name')->all();

        $this->assertSame(['Air Mineral', 'Beras 5kg', 'Telur Omega'],
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?sort=name&direction=asc')));
        $this->assertSame(['Telur Omega', 'Beras 5kg', 'Air Mineral'],
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?sort=name&direction=desc')));

        $this->assertSame('Air Mineral',
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?sort=stock_qty&direction=desc'))[0]);
        $this->assertSame(['Air Mineral', 'Telur Omega', 'Beras 5kg'],
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?sort=default_price&direction=asc')));

        $this->assertSame(['Telur Omega'], $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?search=omega')));
        $this->assertSame(['Air Mineral'], $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?search=AIR-1')));
        $this->assertSame(['Beras 5kg'], $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?search=222')));

        $this->assertSame(['Beras 5kg'], $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?status=inactive')));
        $this->assertCount(2, $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?status=active')));

        // Search combined with sort — "ra" matches Air Mineral and Beras only.
        $this->assertSame(['Beras 5kg', 'Air Mineral'],
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?search=ra&sort=name&direction=desc')));
        $this->assertSame(['Air Mineral', 'Beras 5kg'],
            $names($this->actingAs($owner)->getJson('/api/v1/inventory/products?search=ra&sort=name&direction=asc')));
    }

    public function test_invalid_sort_column_is_rejected(): void
    {
        $owner = $this->user($this->merchant());

        $this->actingAs($owner)->getJson('/api/v1/inventory/products?sort=merchant_id')->assertStatus(422);
    }

    // ── Stock movements ──────────────────────────────────────────────────────

    public function test_stock_in_converts_to_base_units_and_records_cost(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);

        $movement = $this->stockIn($owner, $product, 'tray', 100, 45000)->assertStatus(201)->json('data');

        $this->assertSame('in', $movement['type']);
        $this->assertEquals(100, (float) $movement['qty']);
        $this->assertSame('tray', $movement['unit_label']);
        $this->assertEquals(3000, (float) $movement['qty_base']);
        $this->assertEquals(45000, (float) $movement['unit_cost']);
        $this->assertEquals(1500, (float) $movement['base_unit_cost']);
        $this->assertEquals(0, (float) $movement['stock_before']);
        $this->assertEquals(3000, (float) $movement['stock_after']);

        $fresh = Product::withoutGlobalScopes()->find($product['id']);
        $this->assertEquals(3000, (float) $fresh->stock_qty);
        $this->assertEquals(1500, (float) $fresh->default_cost);
        $this->assertLedgerMatchesCache($product['id']);
    }

    public function test_stock_out_requires_reason_and_reduces_stock(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);
        $this->stockIn($owner, $product, 'tray', 10)->assertStatus(201);
        $tray = $this->unit($product, 'tray');

        $this->actingAs($owner)->postJson('/api/v1/inventory/stock-out', [
            'product_id' => $product['id'], 'product_unit_id' => $tray['id'], 'qty' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors('notes');

        $this->actingAs($owner)->postJson('/api/v1/inventory/stock-out', [
            'product_id' => $product['id'], 'product_unit_id' => $tray['id'], 'qty' => 2, 'notes' => 'Pecah',
        ])->assertStatus(201)->assertJsonPath('data.type', 'out');

        $this->assertEquals(240, (float) Product::withoutGlobalScopes()->find($product['id'])->stock_qty);
        $this->assertLedgerMatchesCache($product['id']);
    }

    public function test_adjustment_records_difference_against_physical_count(): void
    {
        $owner   = $this->user($this->merchant());
        $product = $this->eggOmega($owner);
        $this->stockIn($owner, $product, 'tray', 100)->assertStatus(201);
        $tray = $this->unit($product, 'tray');

        $movement = $this->actingAs($owner)->postJson('/api/v1/inventory/adjustments', [
            'product_id' => $product['id'], 'product_unit_id' => $tray['id'],
            'counted_qty' => 97, 'notes' => 'Stock opname',
        ])->assertStatus(201)->json('data');

        $this->assertSame('adjustment', $movement['type']);
        $this->assertEquals(-90, (float) $movement['qty_base']); // 3000 → 2910 pcs
        $this->assertEquals(2910, (float) $movement['stock_after']);
        $this->assertStringContainsString('Counted 97 tray', $movement['notes']);
        $this->assertLedgerMatchesCache($product['id']);

        // Counting exactly what the system shows is not an adjustment.
        $this->actingAs($owner)->postJson('/api/v1/inventory/adjustments', [
            'product_id' => $product['id'], 'product_unit_id' => $tray['id'],
            'counted_qty' => 97, 'notes' => 'Recount',
        ])->assertStatus(422)->assertJsonValidationErrors('counted_qty');
    }

    public function test_movement_history_filters_by_type_and_product(): void
    {
        $owner = $this->user($this->merchant());
        $egg   = $this->eggOmega($owner);
        $air   = $this->eggOmega($owner, ['name' => 'Air', 'sku' => 'A', 'barcode' => 'A',
            'units' => [['unit_label' => 'btl', 'conversion_to_base' => 1, 'selling_price' => 1]]]);
        $this->stockIn($owner, $egg, 'tray', 10)->assertStatus(201);
        $this->stockIn($owner, $air, 'btl', 5)->assertStatus(201);
        $this->actingAs($owner)->postJson('/api/v1/inventory/stock-out', [
            'product_id' => $egg['id'], 'product_unit_id' => $this->unit($egg, 'tray')['id'], 'qty' => 1, 'notes' => 'x',
        ])->assertStatus(201);

        $this->assertCount(3, $this->actingAs($owner)->getJson('/api/v1/inventory/movements')->json('data'));
        $this->assertCount(2, $this->actingAs($owner)->getJson('/api/v1/inventory/movements?type=in')->json('data'));
        $this->assertCount(2, $this->actingAs($owner)->getJson("/api/v1/inventory/movements?product_id={$egg['id']}")->json('data'));
        $this->assertCount(1, $this->actingAs($owner)->getJson('/api/v1/inventory/movements?search=Air')->json('data'));
    }

    /** Brief §29 — historical purchase costs must never be overwritten. */
    public function test_historical_costs_are_preserved_across_purchases(): void
    {
        $merchant = $this->merchant();
        $owner    = $this->user($merchant);
        $product  = $this->eggOmega($owner);
        $tray     = $this->unit($product, 'tray');

        $first = $this->stockIn($owner, $product, 'tray', 100, 45000)->assertStatus(201)->json('data');

        // Sell 10 trays while the only cost on record is Rp45.000.
        $sale = $this->actingAs($owner)->postJson('/api/v1/pos/transactions', [
            'type' => 'walk_in', 'payment_method' => 'transfer',
            'items' => [['product_unit_id' => $tray['id'], 'qty' => 10]],
        ])->assertStatus(201)->json('data');

        $second = $this->stockIn($owner, $product, 'tray', 100, 48000)->assertStatus(201)->json('data');

        $this->assertEquals(45000, (float) StockMovement::withoutGlobalScopes()->find($first['id'])->unit_cost);
        $this->assertEquals(48000, (float) StockMovement::withoutGlobalScopes()->find($second['id'])->unit_cost);
        $this->assertEquals(45000, (float) DB::table('pos_transaction_items')
            ->where('pos_transaction_id', $sale['id'])->value('unit_cost'),
            'the sale keeps the cost that applied when it happened');

        $fresh = Product::withoutGlobalScopes()->find($product['id']);
        $this->assertEquals(5700, (float) $fresh->stock_qty); // 100 - 10 + 100 trays = 190 trays
        $this->assertEquals(1600, (float) $fresh->default_cost); // current cost per pcs = 48.000 / 30
        $this->assertLedgerMatchesCache($product['id']);
    }

    // ── Tenant isolation ─────────────────────────────────────────────────────

    public function test_merchant_cannot_see_or_change_another_merchants_inventory(): void
    {
        $ownerA   = $this->user($this->merchant());
        $ownerB   = $this->user($this->merchant());
        $productA = $this->eggOmega($ownerA);
        $productB = $this->eggOmega($ownerB);
        $this->stockIn($ownerA, $productA, 'tray', 10)->assertStatus(201);

        $this->assertCount(1, $this->actingAs($ownerB)->getJson('/api/v1/inventory/products')->json('data'));
        $this->assertCount(0, $this->actingAs($ownerB)->getJson('/api/v1/inventory/movements')->json('data'));

        $this->actingAs($ownerB)->getJson("/api/v1/inventory/products/{$productA['id']}")->assertStatus(404);
        $this->actingAs($ownerB)->putJson("/api/v1/inventory/products/{$productA['id']}", [
            'name' => 'Hijacked', 'units' => [['unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 1]],
        ])->assertStatus(404);
        $this->actingAs($ownerB)->deleteJson("/api/v1/inventory/products/{$productA['id']}")->assertStatus(404);

        // Stock operations with A's ids from B's session
        $this->actingAs($ownerB)->postJson('/api/v1/inventory/stock-in', [
            'product_id' => $productA['id'], 'product_unit_id' => $this->unit($productA, 'tray')['id'], 'qty' => 5,
        ])->assertStatus(422);

        // B's own product with A's unit id
        $this->actingAs($ownerB)->postJson('/api/v1/inventory/stock-in', [
            'product_id' => $productB['id'], 'product_unit_id' => $this->unit($productA, 'tray')['id'], 'qty' => 5,
        ])->assertStatus(422);

        $this->assertEquals(300, (float) Product::withoutGlobalScopes()->find($productA['id'])->stock_qty);
        $this->assertSame('Telur Omega', Product::withoutGlobalScopes()->find($productA['id'])->name);
    }

    public function test_summary_counts_stock_state(): void
    {
        $owner = $this->user($this->merchant());
        $egg   = $this->eggOmega($owner, ['low_stock_threshold' => 300]);
        $this->eggOmega($owner, ['name' => 'Kosong', 'sku' => 'K', 'barcode' => 'K',
            'units' => [['unit_label' => 'pcs', 'conversion_to_base' => 1, 'selling_price' => 1]]]);
        $this->stockIn($owner, $egg, 'tray', 5, 45000)->assertStatus(201); // 150 pcs, below 300

        $this->actingAs($owner)->getJson('/api/v1/inventory/summary')
            ->assertOk()
            ->assertJsonPath('data.active_products', 2)
            ->assertJsonPath('data.out_of_stock', 1)
            ->assertJsonPath('data.low_stock', 1)
            ->assertJsonPath('data.stock_value', 225000)
            ->assertJsonPath('data.movements_today', 1);
    }
}
