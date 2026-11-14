<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Per-customer buying habits for the CRM page, derived from delivery_orders. Read-only.
 *
 * A "purchase day" is a calendar date with at least one order that was not cancelled or failed
 * (requested_delivery_date, falling back to the order's creation date). Several orders on the
 * same day count as one purchase day, so the gap between purchases is never zero.
 *
 * Habits (average gap, usual weekdays, usual products) use only the customer's most recent
 * HABIT_WINDOW purchase days, so they follow current behaviour rather than the whole history.
 */
class CustomerHabitService
{
    public const HABIT_WINDOW = 12;

    /** Upper bound (inclusive, in days) of each interval category, checked in order. */
    public const CATEGORIES = [
        'frequent'   => 3,
        'weekly'     => 9,
        'biweekly'   => 18,
        'monthly'    => 40,
        'occasional' => PHP_INT_MAX,
    ];

    /** A weekday is "usual" when it holds at least this share of recent purchase days (and 2+ of them). */
    private const USUAL_WEEKDAY_SHARE = 0.3;

    /** A single-purchase customer counts as lapsed after this many days. */
    private const ONE_TIME_LAPSE_DAYS = 45;

    public function forMerchant(int $merchantId, CarbonImmutable $today): array
    {
        $todayStr = $today->toDateString();

        $customers = DB::table('customers')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->get(['id', 'customer_name', 'phone', 'default_address', 'cluster'])
            ->keyBy('id');

        $days     = []; // customer_id => [Y-m-d => ['orders' => int, 'value' => float, 'products' => [key => name]]]
        $upcoming = []; // customer_id => earliest order date after today

        $rows = DB::table('delivery_orders')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->whereNotNull('customer_id')
            ->whereNotIn('status', ['cancelled', 'failed'])
            ->select(['customer_id', 'requested_delivery_date', 'order_created_at', 'created_at', 'items', 'product_name', 'order_value'])
            ->orderBy('id')
            ->cursor();

        foreach ($rows as $row) {
            $cid  = (int) $row->customer_id;
            $date = substr((string) ($row->requested_delivery_date ?? $row->order_created_at ?? $row->created_at), 0, 10);
            if (!isset($customers[$cid]) || strlen($date) !== 10) {
                continue;
            }

            if ($date > $todayStr) {
                if (!isset($upcoming[$cid]) || $date < $upcoming[$cid]) {
                    $upcoming[$cid] = $date;
                }
                continue;
            }

            $day = $days[$cid][$date] ?? ['orders' => 0, 'value' => 0.0, 'products' => []];
            $day['orders']++;
            $day['value'] += (float) $row->order_value;
            foreach ($this->productNames($row->items, $row->product_name) as $key => $name) {
                $day['products'][$key] = $name;
            }
            $days[$cid][$date] = $day;
        }

        $result = [];
        foreach ($days as $cid => $purchaseDays) {
            ksort($purchaseDays);
            $result[] = $this->summarise($customers[$cid], $purchaseDays, $upcoming[$cid] ?? null, $todayStr);
        }

        // Customers who only have future orders so far
        foreach (array_diff_key($upcoming, $days) as $cid => $date) {
            $result[] = $this->summarise($customers[$cid], [], $date, $todayStr);
        }

        usort($result, fn($a, $b) => strcmp($b['last_purchase_date'] ?? '', $a['last_purchase_date'] ?? ''));

        return [
            'today'        => $todayStr,
            'generated_at' => now()->toIso8601String(),
            'habit_window' => self::HABIT_WINDOW,
            'summary'      => [
                'customers'       => count($result),
                'by_category'     => array_count_values(array_column($result, 'category')),
                'by_status'       => array_count_values(array_column($result, 'status')),
                'never_purchased' => $customers->count() - count($result),
            ],
            'customers'    => $result,
        ];
    }

    private function summarise(object $customer, array $purchaseDays, ?string $upcoming, string $today): array
    {
        $dates  = array_keys($purchaseDays);
        $recent = array_slice($dates, -self::HABIT_WINDOW);
        $last   = $dates ? end($dates) : null;

        $gaps = [];
        for ($i = 1; $i < count($recent); $i++) {
            $gaps[] = $this->daysBetween($recent[$i - 1], $recent[$i]);
        }
        $avgGap = $gaps ? round(array_sum($gaps) / count($gaps), 1) : null;

        // Weekday counts, index 0 = Monday … 6 = Sunday
        $weekdays = array_fill(0, 7, 0);
        foreach ($recent as $d) {
            $weekdays[(int) date('N', strtotime($d)) - 1]++;
        }
        $usualDays = [];
        foreach ($weekdays as $i => $n) {
            if ($n >= 2 && $n / count($recent) >= self::USUAL_WEEKDAY_SHARE) {
                $usualDays[$i + 1] = $n; // ISO weekday 1 = Monday
            }
        }
        arsort($usualDays);

        $productCounts = [];
        $productNames  = [];
        foreach ($recent as $d) {
            foreach ($purchaseDays[$d]['products'] as $key => $name) {
                $productCounts[$key] = ($productCounts[$key] ?? 0) + 1;
                $productNames[$key]  = $name;
            }
        }
        arsort($productCounts);
        $topProducts = [];
        foreach (array_slice($productCounts, 0, 3, true) as $key => $n) {
            $topProducts[] = ['name' => $productNames[$key], 'count' => $n, 'share' => round($n / count($recent), 2)];
        }

        $daysSince = $last ? $this->daysBetween($last, $today) : null;
        $category  = $avgGap === null ? ($last ? 'one_time' : 'new') : $this->category($avgGap);

        // Next expected purchase and follow-up status
        $nextExpected = null;
        if ($upcoming) {
            $status       = 'scheduled';
            $nextExpected = $upcoming;
        } elseif ($avgGap === null) {
            $status = $daysSince > self::ONE_TIME_LAPSE_DAYS ? 'lapsed' : 'one_time';
        } else {
            $nextExpected = date('Y-m-d', strtotime($last . ' +' . max(1, (int) round($avgGap)) . ' days'));
            $daysUntil    = $this->daysBetween($today, $nextExpected);
            $status = match (true) {
                $daysSince > 2 * $avgGap + 7 => 'lapsed',
                $daysUntil < -1              => 'overdue',
                $daysUntil <= 1              => 'due',
                default                      => 'on_track',
            };
        }

        return [
            'customer_id'         => (int) $customer->id,
            'customer_name'       => $customer->customer_name,
            'phone'               => $customer->phone,
            'address'             => $customer->default_address,
            'cluster'             => $customer->cluster,
            'purchase_days'       => count($dates),
            'total_orders'        => array_sum(array_column($purchaseDays, 'orders')),
            'total_value'         => round(array_sum(array_column($purchaseDays, 'value')), 2),
            'first_purchase_date' => $dates[0] ?? null,
            'last_purchase_date'  => $last,
            'days_since_last'     => $daysSince,
            'avg_gap_days'        => $avgGap,
            'category'            => $category,
            'weekday_counts'      => $weekdays,
            'usual_weekdays'      => array_keys($usualDays),
            'top_products'        => $topProducts,
            'next_expected_date'  => $nextExpected,
            'upcoming_order_date' => $upcoming,
            'status'              => $status,
        ];
    }

    private function category(float $avgGap): string
    {
        foreach (self::CATEGORIES as $name => $max) {
            if ($avgGap <= $max) {
                return $name;
            }
        }
        return 'occasional';
    }

    /** Whole days from $from to $to (both Y-m-d). */
    private function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / 86400);
    }

    /**
     * Product names in one order, keyed by a lower-case key. Uses the items list when present,
     * otherwise splits the product_name summary ("Galon x2, Gas 3kg x1") and drops the quantity.
     *
     * @return array<string, string>
     */
    private function productNames(?string $items, ?string $productName): array
    {
        $names = [];
        $list  = $items ? json_decode($items, true) : null;

        if (is_array($list) && $list) {
            foreach ($list as $item) {
                $names[] = is_array($item) ? ($item['name'] ?? '') : '';
            }
        } elseif ($productName) {
            foreach (explode(',', $productName) as $part) {
                $names[] = preg_replace('/\s*[x×]\s*\d+(?:[.,]\d+)?\s*$/iu', '', $part);
            }
        }

        $out = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $out[mb_strtolower($name)] = $name;
            }
        }
        return $out;
    }
}
