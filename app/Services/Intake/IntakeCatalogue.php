<?php

namespace App\Services\Intake;

use Illuminate\Support\Facades\DB;

/**
 * The merchant's sellable products for the bot: one entry per active product unit, with its
 * own price. The model only sees ids and names; prices are always looked up here.
 */
class IntakeCatalogue
{
    /** @var array<int, array{id: int, product_id: int, product: string, unit: string, name: string, price: float, conversion: float, stock: float}> */
    private array $entries;

    public function __construct(public readonly int $merchantId)
    {
        $this->entries = DB::table('product_units as u')
            ->join('products as p', 'p.id', '=', 'u.product_id')
            ->where('u.merchant_id', $merchantId)->where('p.merchant_id', $merchantId)
            ->where('u.is_active', true)->where('p.is_active', true)
            ->orderBy('p.name')->orderBy('u.sort_order')->orderBy('u.id')
            ->limit((int) config('intake.catalogue_limit', 200))
            ->get(['u.id', 'u.product_id', 'p.name as product', 'u.unit_label as unit', 'u.selling_price as price', 'u.conversion_to_base', 'p.stock_qty'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => [
                'id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'product' => trim($r->product),
                'unit' => trim($r->unit), 'name' => trim($r->product) . ' (' . trim($r->unit) . ')', 'price' => (float) $r->price,
                'conversion' => max(0.001, (float) $r->conversion_to_base), 'stock' => (float) $r->stock_qty, // stock in the product's base unit
            ]])->all();
    }

    /** For the model: id and "Product (unit)" */
    public function forModel(): array
    {
        return array_values(array_map(fn ($e) => ['id' => $e['id'], 'name' => $e['name']], $this->entries));
    }

    public function find(?int $id): ?array
    {
        return $id !== null ? ($this->entries[$id] ?? null) : null;
    }

    /** @return list<array{id: int, product_id: int, product: string, unit: string, name: string, price: float, conversion: float, stock: float}> */
    public function entries(): array
    {
        return array_values($this->entries);
    }

    /** Whole units of this entry in stock (the product's stock is kept in its base unit) */
    public static function unitsInStock(array $entry): int
    {
        return (int) floor(max(0, $entry['stock']) / $entry['conversion'] + 1e-9);
    }

    public function isEmpty(): bool
    {
        return !$this->entries;
    }
}
