<?php

namespace App\Services\Pos;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only code path that changes stock. Every change writes one append-only
 * stock_movements row and updates the cached products.stock_qty in the same
 * DB transaction, with the product row locked, so the cache always equals
 * SUM(stock_movements.qty_base).
 *
 * Costing is last-cost: each stock-in records its own cost on its movement row
 * and becomes the product's current default_cost. Sales snapshot the cost at the
 * moment of sale, so later purchases at a different cost never change history.
 */
class InventoryService
{
    public function stockIn(int $merchantId, int $productId, int $unitId, float $qty, ?float $unitCost, ?string $notes, int $userId): StockMovement
    {
        return DB::transaction(function () use ($merchantId, $productId, $unitId, $qty, $unitCost, $notes, $userId) {
            $product = $this->lockProduct($merchantId, $productId);
            $unit    = $this->unitFor($product, $unitId);
            $base    = round($qty * (float) $unit->conversion_to_base, 3);

            return $this->post($product, StockMovement::TYPE_IN, $unit, $qty, $base, $unitCost, null, null, $notes, $userId);
        });
    }

    public function stockOut(int $merchantId, int $productId, int $unitId, float $qty, string $notes, int $userId): StockMovement
    {
        return DB::transaction(function () use ($merchantId, $productId, $unitId, $qty, $notes, $userId) {
            $product = $this->lockProduct($merchantId, $productId);
            $unit    = $this->unitFor($product, $unitId);
            $base    = -round($qty * (float) $unit->conversion_to_base, 3);

            return $this->post($product, StockMovement::TYPE_OUT, $unit, $qty, $base, null, null, null, $notes, $userId);
        });
    }

    /**
     * Sets stock to a physically counted quantity. Records the signed difference in base
     * units, so the ledger explains exactly how much the count moved the balance.
     */
    public function adjust(int $merchantId, int $productId, int $unitId, float $countedQty, string $notes, int $userId): StockMovement
    {
        return DB::transaction(function () use ($merchantId, $productId, $unitId, $countedQty, $notes, $userId) {
            $product     = $this->lockProduct($merchantId, $productId);
            $countUnit   = $this->unitFor($product, $unitId);
            $countedBase = round($countedQty * (float) $countUnit->conversion_to_base, 3);
            $delta       = round($countedBase - (float) $product->stock_qty, 3);

            if ($delta == 0.0) {
                throw ValidationException::withMessages([
                    'counted_qty' => ['Counted stock already matches system stock — no adjustment needed.'],
                ]);
            }

            $baseUnit = $this->baseUnitFor($product);
            $note     = trim("Counted {$countedQty} {$countUnit->unit_label}. {$notes}");

            return $this->post($product, StockMovement::TYPE_ADJUSTMENT, $baseUnit, abs($delta), $delta, null, null, null, $note, $userId);
        });
    }

    /**
     * Records a POS sale. The caller must already hold a lock on $product inside its own
     * transaction (PosTransactionService locks every product in the cart up front).
     */
    public function recordSale(Product $product, ProductUnit $unit, float $qty, int $transactionId, int $userId): StockMovement
    {
        $base = -round($qty * (float) $unit->conversion_to_base, 3);

        return $this->post($product, StockMovement::TYPE_SALE, $unit, $qty, $base, null, 'pos_transaction', $transactionId, null, $userId);
    }

    public function lockProduct(int $merchantId, int $productId): Product
    {
        $product = Product::where('merchant_id', $merchantId)->lockForUpdate()->find($productId);

        if (!$product) {
            throw ValidationException::withMessages(['product_id' => ['Product not found.']]);
        }

        return $product;
    }

    private function unitFor(Product $product, int $unitId): ProductUnit
    {
        $unit = ProductUnit::where('merchant_id', $product->merchant_id)
            ->where('product_id', $product->id)
            ->find($unitId);

        if (!$unit) {
            throw ValidationException::withMessages(['product_unit_id' => ['Unit does not belong to this product.']]);
        }

        return $unit;
    }

    private function baseUnitFor(Product $product): ProductUnit
    {
        $unit = ProductUnit::where('merchant_id', $product->merchant_id)
            ->where('product_id', $product->id)
            ->where('conversion_to_base', 1)
            ->first();

        if (!$unit) {
            throw ValidationException::withMessages(['product_id' => ['Product has no base unit.']]);
        }

        return $unit;
    }

    private function post(
        Product $product,
        string $type,
        ProductUnit $unit,
        float $qty,
        float $signedBase,
        ?float $unitCost,
        ?string $referenceType,
        ?int $referenceId,
        ?string $notes,
        int $userId,
    ): StockMovement {
        $conversion = (float) $unit->conversion_to_base;
        $before     = round((float) $product->stock_qty, 3);
        $after      = round($before + $signedBase, 3);
        $baseCost   = $unitCost !== null ? round($unitCost / $conversion, 4) : null;

        $movement = StockMovement::create([
            'merchant_id'        => $product->merchant_id,
            'product_id'         => $product->id,
            'product_unit_id'    => $unit->id,
            'type'               => $type,
            'qty'                => round($qty, 3),
            'unit_label'         => $unit->unit_label,
            'conversion_to_base' => $conversion,
            'qty_base'           => $signedBase,
            'unit_cost'          => $unitCost !== null ? round($unitCost, 2) : null,
            'base_unit_cost'     => $baseCost,
            'stock_before'       => $before,
            'stock_after'        => $after,
            'reference_type'     => $referenceType,
            'reference_id'       => $referenceId,
            'notes'              => $notes,
            'created_by'         => $userId,
        ]);

        $product->stock_qty = $after;
        if ($type === StockMovement::TYPE_IN && $baseCost !== null) {
            $product->default_cost = $baseCost;
        }
        $product->save();

        return $movement;
    }
}
