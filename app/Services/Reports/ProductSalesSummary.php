<?php

namespace App\Services\Reports;

use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use Illuminate\Support\Facades\DB;

/**
 * "Product sales summary" of the Cashier Report: per product (and unit), the quantity sold, the
 * number of orders and the value, over the same orders as the cashier table (orders with a
 * cashier name, by the date the order was created) minus cancelled and failed orders.
 *
 * Orders made since order_line_items exist carry their lines with the price at order time (POS,
 * chat; New Order without prices): fully priced lines are used as they are. Older orders keep
 * their products as name + quantity, without a price per product. The value is exact
 * for a one-product order (its whole value) and for a POS sale (its line totals). An order with
 * several products is split in proportion to each product's own price — its average price in the
 * one-product orders and POS sales of the same dates, else its catalogue price — and that share
 * is reported as estimated. When a product of such an order has no price to go by, the order is
 * not split at all and its value is reported as "not split per product", together with POS
 * discounts and delivery fees, so the grand total always equals the value of the counted orders.
 */
class ProductSalesSummary
{
    public const EXCLUDED_STATUSES = ['cancelled', 'failed'];

    private array $products = [];

    public function build(int $merchantId, string $startDate, string $endDate): array
    {
        $base = DeliveryOrder::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->whereNotNull('cashier_name')
            ->whereBetween(DB::raw('DATE(order_created_at)'), [$startDate, $endDate]);

        $catalogue = $this->catalogue($merchantId);
        $this->products = [];
        $priced  = [];   // product key => [quantity, value] from exact prices, for the split
        $mixed   = [];   // orders with several typed products, split once all prices are known
        $unsplit = ['orders' => 0, 'value' => 0.0];
        $totals  = ['orders' => 0, 'value' => 0.0, 'estimated_value' => 0.0];

        (clone $base)->whereNotIn('status', self::EXCLUDED_STATUSES)
            ->select(['id', 'items', 'product_name', 'order_value'])
            ->chunkById(1000, function ($orders) use ($merchantId, $catalogue, &$priced, &$mixed, &$unsplit, &$totals) {
                $posLines = $this->storedLines($merchantId, $orders->pluck('id')->all()) + $this->posLines($merchantId, $orders->pluck('id')->all());

                foreach ($orders as $order) {
                    $value = (float) $order->order_value;
                    $totals['orders']++;
                    $totals['value'] += $value;

                    $pos   = isset($posLines[$order->id]);
                    $lines = $pos ? $posLines[$order->id] : $this->orderLines($order, $catalogue['names']);
                    if (!$lines) {
                        $unsplit['orders']++;
                        $unsplit['value'] += $value;
                        continue;
                    }
                    if (!$pos && count($lines) > 1) {
                        $mixed[] = [$lines, $value];
                        continue;
                    }

                    $attributed = 0.0;
                    foreach ($lines as $line) {
                        $lineValue = $pos ? $line['value'] : $value;
                        $key = $this->add($line, $lineValue);
                        $priced[$key][0] = ($priced[$key][0] ?? 0) + $line['quantity'];
                        $priced[$key][1] = ($priced[$key][1] ?? 0) + $lineValue;
                        $attributed += $lineValue;
                    }
                    $rest = round($value - $attributed, 2); // a POS sale's delivery fee minus discount
                    if ($rest != 0.0) {
                        $unsplit['orders']++;
                        $unsplit['value'] += $rest;
                    }
                }
            });

        foreach ($mixed as [$lines, $value]) {
            $weights = [];
            foreach ($lines as $i => $line) {
                $key   = $this->key($line);
                $price = isset($priced[$key]) && $priced[$key][0] > 0 ? $priced[$key][1] / $priced[$key][0] : ($catalogue['prices'][$key] ?? 0);
                $weights[$i] = $price > 0 ? $price * $line['quantity'] : null;
            }
            $sum = array_sum(array_filter($weights));
            $split = $sum > 0 && !in_array(null, $weights, true);

            $seen = [];
            foreach ($lines as $i => $line) {
                $share = $split ? $value * $weights[$i] / $sum : 0.0;
                $key = $this->add($line, $share, $seen);
                if (!isset($seen[$key])) {
                    $this->products[$key][$split ? 'estimated_orders' : 'unsplit_orders']++;
                }
                $this->products[$key]['estimated_value'] += $share;
                $seen[$key] = true;
            }
            if ($split) {
                $totals['estimated_value'] += $value;
            } else {
                $unsplit['orders']++;
                $unsplit['value'] += $value;
            }
        }

        $rows = collect($this->products)
            ->map(fn ($r) => array_merge($r, [
                'quantity' => round($r['quantity'], 3), 'value' => round($r['value'], 2), 'estimated_value' => round($r['estimated_value'], 2),
            ]))
            ->sort(fn ($a, $b) => [$b['quantity'], $b['orders'], $a['product']] <=> [$a['quantity'], $a['orders'], $b['product']])
            ->values();

        return [
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'excluded_statuses' => self::EXCLUDED_STATUSES,
            'excluded_orders'   => (clone $base)->whereIn('status', self::EXCLUDED_STATUSES)->count(),
            'rows'              => $rows,
            'unsplit'           => ['orders' => $unsplit['orders'], 'value' => round($unsplit['value'], 2)],
            'totals'            => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $totals),
        ];
    }

    /** Adds a product line (quantity, value, and the order once per product) and returns its key */
    private function add(array $line, float $value, array $seen = []): string
    {
        $key = $this->key($line);
        $this->products[$key] ??= ['product' => $line['name'], 'unit' => $line['unit'], 'quantity' => 0.0, 'orders' => 0,
            'value' => 0.0, 'estimated_value' => 0.0, 'estimated_orders' => 0, 'unsplit_orders' => 0];
        $this->products[$key]['quantity'] += $line['quantity'];
        $this->products[$key]['value'] += $value;
        if (!isset($seen[$key])) {
            $this->products[$key]['orders']++;
        }
        return $key;
    }

    private function key(array $line): string
    {
        return mb_strtolower($line['name']) . '|' . mb_strtolower((string) $line['unit']);
    }

    /**
     * Product lines of an order that is not a POS sale: its items, or (older orders) the
     * product_name summary "Galon x2, Gas 3kg". A line without a quantity counts as 1. A name
     * written "Product (unit)" for a product and unit in the merchant's catalogue is shown as
     * that product and unit, so it adds up with the same product sold at the POS.
     *
     * @return list<array{name: string, unit: ?string, quantity: float}>
     */
    private function orderLines(DeliveryOrder $order, array $names): array
    {
        $raw = [];
        if (is_array($order->items) && $order->items) {
            foreach ($order->items as $item) {
                $raw[] = [is_array($item) ? ($item['name'] ?? '') : '', is_array($item) ? ($item['quantity'] ?? null) : null];
            }
        } elseif ($order->product_name) {
            foreach (explode(',', $order->product_name) as $part) {
                preg_match('/^(.*?)\s*[x×]\s*(\d+(?:[.,]\d+)?)\s*$/iu', trim($part), $m)
                    ? $raw[] = [$m[1], str_replace(',', '.', $m[2])]
                    : $raw[] = [$part, null];
            }
        }

        $lines = [];
        foreach ($raw as [$name, $quantity]) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
            if ($name === '') {
                continue;
            }
            [$name, $unit] = $names[mb_strtolower($name)] ?? [$name, null];
            $lines[] = ['name' => $name, 'unit' => $unit, 'quantity' => is_numeric($quantity) ? (float) $quantity : 1.0];
        }

        // The same product twice in one order is one line
        $merged = [];
        foreach ($lines as $line) {
            $key = $this->key($line);
            isset($merged[$key]) ? $merged[$key]['quantity'] += $line['quantity'] : $merged[$key] = $line;
        }
        return array_values($merged);
    }

    /**
     * Stored line items of the orders whose every line has a price (POS, chat), by order id.
     *
     * @return array<int, list<array{name: string, unit: ?string, quantity: float, value: float}>>
     */
    private function storedLines(int $merchantId, array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }
        $lines = [];
        DB::table('order_line_items')->where('merchant_id', $merchantId)->whereIn('delivery_order_id', $orderIds)
            ->orderBy('delivery_order_id')->orderBy('position')
            ->get(['delivery_order_id', 'name', 'unit', 'quantity', 'line_total'])
            ->groupBy('delivery_order_id')
            ->each(function ($rows, $orderId) use (&$lines) {
                if ($rows->contains(fn ($r) => $r->line_total === null || $r->quantity === null)) {
                    return; // no price per product: the order is read as before
                }
                $lines[(int) $orderId] = $rows->map(fn ($r) => [
                    'name' => trim($r->name), 'unit' => $r->unit !== null ? trim($r->unit) : null,
                    'quantity' => (float) $r->quantity, 'value' => (float) $r->line_total,
                ])->all();
            });
        return $lines;
    }

    /**
     * The priced lines of the orders that were POS sales, by order id.
     *
     * @return array<int, list<array{name: string, unit: string, quantity: float, value: float}>>
     */
    private function posLines(int $merchantId, array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }
        $lines = [];
        DB::table('pos_transaction_items as i')
            ->join('pos_transactions as t', 't.id', '=', 'i.pos_transaction_id')
            ->where('t.merchant_id', $merchantId)
            ->whereIn('t.delivery_order_id', $orderIds)
            ->orderBy('i.id')
            ->get(['t.delivery_order_id', 'i.name_snapshot', 'i.unit_label_snapshot', 'i.qty', 'i.subtotal'])
            ->each(function ($l) use (&$lines) {
                $lines[(int) $l->delivery_order_id][] = [
                    'name' => trim($l->name_snapshot), 'unit' => trim($l->unit_label_snapshot),
                    'quantity' => (float) $l->qty, 'value' => (float) $l->subtotal,
                ];
            });
        return $lines;
    }

    /**
     * The merchant's catalogue: "product (unit)" in lower case => [product name, unit label], and
     * the selling price per product key.
     */
    private function catalogue(int $merchantId): array
    {
        $names = $prices = [];
        DB::table('product_units as u')
            ->join('products as p', 'p.id', '=', 'u.product_id')
            ->where('p.merchant_id', $merchantId)
            ->get(['p.name', 'u.unit_label', 'u.selling_price'])
            ->each(function ($r) use (&$names, &$prices) {
                $name = trim(preg_replace('/\s+/u', ' ', $r->name));
                $names[mb_strtolower("{$name} ({$r->unit_label})")] = [$name, $r->unit_label];
                if ((float) $r->selling_price > 0) {
                    $prices[$this->key(['name' => $name, 'unit' => $r->unit_label])] = (float) $r->selling_price;
                }
            });
        return ['names' => $names, 'prices' => $prices];
    }
}
