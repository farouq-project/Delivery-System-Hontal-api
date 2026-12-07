<?php

namespace App\Services\Orders;

use App\Models\DeliveryOrder;
use App\Models\OrderLineItem;
use App\Models\Scopes\MerchantScope;
use Illuminate\Support\Facades\DB;

/**
 * Stores an order's product lines in order_line_items: product, unit, quantity and the unit price
 * at order time. POS and chat orders know every price; an order typed in New Order has names and
 * quantities only, so its lines are linked to the catalogue where the name matches exactly and
 * keep no price. Writing lines never stops the order itself: a failure is reported and skipped.
 */
class OrderLines
{
    /**
     * Replaces the order's lines with priced ones.
     *
     * @param list<array{name: string, unit?: ?string, quantity: ?float, unit_price?: ?float, line_total?: ?float,
     *                   product_id?: ?int, product_unit_id?: ?int}> $lines
     */
    public static function write(DeliveryOrder $order, array $lines, string $source): void
    {
        try {
            OrderLineItem::withoutGlobalScope(MerchantScope::class)->where('delivery_order_id', $order->id)->delete();
            $now = now();
            $rows = [];
            foreach (array_values($lines) as $i => $l) {
                $qty = isset($l['quantity']) ? (float) $l['quantity'] : null;
                $price = isset($l['unit_price']) ? round((float) $l['unit_price'], 2) : null;
                $rows[] = [
                    'merchant_id' => $order->merchant_id, 'delivery_order_id' => $order->id, 'customer_id' => $order->customer_id,
                    'product_id' => $l['product_id'] ?? null, 'product_unit_id' => $l['product_unit_id'] ?? null,
                    'name' => mb_substr(trim((string) $l['name']), 0, 255), 'unit' => isset($l['unit']) ? mb_substr((string) $l['unit'], 0, 30) : null,
                    'quantity' => $qty, 'unit_price' => $price,
                    'line_total' => isset($l['line_total']) ? round((float) $l['line_total'], 2) : ($price !== null && $qty !== null ? round($price * $qty, 2) : null),
                    'source' => $source, 'position' => $i, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($rows) {
                OrderLineItem::withoutGlobalScope(MerchantScope::class)->insert($rows);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Lines from the order's items list (New Order): names and quantities, matched to the catalogue by exact name */
    public static function fromItems(DeliveryOrder $order, string $source = 'manual'): void
    {
        try {
            $items = is_array($order->items) ? $order->items : [];
            if (!$items && $order->product_name) {
                // Older style: "Galon x2, Gas 3kg" in product_name
                foreach (explode(',', (string) $order->product_name) as $part) {
                    preg_match('/^(.*?)\s*[x×]\s*(\d+(?:[.,]\d+)?)\s*$/iu', trim($part), $m)
                        ? $items[] = ['name' => $m[1], 'quantity' => str_replace(',', '.', $m[2])]
                        : $items[] = ['name' => $part, 'quantity' => null];
                }
            }
            $catalogue = self::catalogue((int) $order->merchant_id);
            $lines = [];
            foreach ($items as $item) {
                $name = trim(preg_replace('/\s+/u', ' ', (string) ($item['name'] ?? '')));
                if ($name === '') {
                    continue;
                }
                $match = $catalogue[mb_strtolower($name)] ?? null;
                $lines[] = [
                    'name' => $match['product'] ?? $name, 'unit' => $match['unit'] ?? null,
                    'quantity' => is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : null,
                    'product_id' => $match['product_id'] ?? null, 'product_unit_id' => $match['unit_id'] ?? null,
                ];
            }
            self::write($order, $lines, $source);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** "product (unit)" and, for a product with one unit, "product" (lower case) => the product and unit */
    private static function catalogue(int $merchantId): array
    {
        $map = [];
        $rows = DB::table('product_units as u')->join('products as p', 'p.id', '=', 'u.product_id')
            ->where('p.merchant_id', $merchantId)->get(['p.id as product_id', 'p.name', 'u.id as unit_id', 'u.unit_label']);
        $units = $rows->groupBy('product_id')->map->count();
        foreach ($rows as $r) {
            $entry = ['product_id' => (int) $r->product_id, 'unit_id' => (int) $r->unit_id, 'product' => trim($r->name), 'unit' => $r->unit_label];
            $map[mb_strtolower(trim($r->name) . " ({$r->unit_label})")] = $entry;
            if ($units[$r->product_id] === 1) {
                $map[mb_strtolower(trim($r->name))] ??= $entry;
            }
        }
        return $map;
    }
}
