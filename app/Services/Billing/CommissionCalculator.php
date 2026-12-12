<?php

namespace App\Services\Billing;

use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What an agreement bills for a month, order by order.
 *
 * The month an order belongs to is its delivery date (requested_delivery_date, the date every sales report uses), in the
 * merchant's time zone. Within the agreement's days of that month, an order counts when:
 *   - it was delivered (cancelled orders never count; pending, assigned, on the way and failed ones do not count yet);
 *   - it was recorded in Hontal on or after the agreement's first day (no back-billing of older orders);
 *   - under a later revenue-share agreement (customer_scope new_only): its customer is not one of the merchant's
 *     customers that already existed when the agreement started (merchant_agreement_customers).
 * The amount is the order's recorded value (delivery_orders.order_value) as it stands; a refund or return after delivery
 * does not change it. Commission = round(eligible amount × rate / 100) in whole rupiah.
 */
class CommissionCalculator
{
    public const REASONS = [
        'cancelled'         => 'Cancelled',
        'not_completed'     => 'Not delivered (yet)',
        'before_agreement'  => 'Recorded before the agreement started',
        'existing_customer' => 'Customer existed before this agreement',
        'no_customer'       => 'No customer on the order',
    ];

    public static function timezone(int $merchantId): string
    {
        return Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('timezone') ?: config('app.timezone', 'Asia/Jakarta');
    }

    /** "2026-12" → [first day, last day] */
    public static function monthBounds(string $period): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m', $period);

        return [$first->toDateString(), $first->endOfMonth()->toDateString()];
    }

    /**
     * The agreement's days within the month, or null when it covers none of them (or never became active).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function window(MerchantAgreement $agreement, string $period): ?array
    {
        if (!$agreement->wasActivated()) {
            return null;
        }
        [$first, $last] = self::monthBounds($period);
        $start = max($first, $agreement->starts_on->toDateString());
        $end = min($last, $agreement->lastDay() ?? $last);

        return $start <= $end ? [$start, $end] : null;
    }

    /**
     * @return array{period: string, period_start: ?string, period_end: ?string, type: string, commission_rate: ?float,
     *   orders: int, eligible_orders: int, eligible_amount: float, cancelled_orders: int, excluded_orders: int,
     *   excluded_by_reason: array<string, int>, amount_due: int, lines: list<array>}
     */
    public function calculate(MerchantAgreement $agreement, string $period): array
    {
        $window = self::window($agreement, $period);
        $result = [
            'period' => $period, 'period_start' => $window[0] ?? null, 'period_end' => $window[1] ?? null,
            'type' => $agreement->isRevenueShare() ? 'commission' : 'subscription',
            'commission_rate' => $agreement->isRevenueShare() ? (float) $agreement->commission_rate : null,
            'orders' => 0, 'eligible_orders' => 0, 'eligible_amount' => 0.0, 'cancelled_orders' => 0, 'excluded_orders' => 0,
            'excluded_by_reason' => [], 'amount_due' => 0, 'lines' => [],
        ];
        if (!$window) {
            return $result;
        }
        if (!$agreement->isRevenueShare()) {
            $result['orders'] = $this->orders($agreement->merchant_id, $window)->count();
            $result['amount_due'] = (int) $agreement->monthly_fee;

            return $result;
        }

        $tz = self::timezone($agreement->merchant_id);
        $recordedFrom = CarbonImmutable::parse($agreement->starts_on->toDateString(), $tz)->startOfDay()
            ->setTimezone(config('app.timezone'))->toDateTimeString();
        $existing = $agreement->customer_scope === MerchantAgreement::SCOPE_NEW_ONLY
            ? DB::table('merchant_agreement_customers')->where('agreement_id', $agreement->id)->pluck('customer_id')->flip()
            : null;

        $eligibleCents = 0;
        foreach ($this->orders($agreement->merchant_id, $window)->cursor() as $o) {
            $recordedAt = (string) ($o->order_created_at ?? $o->created_at);
            $reason = match (true) {
                $o->status === 'cancelled' => 'cancelled',
                $o->status !== 'delivered' => 'not_completed',
                $recordedAt < $recordedFrom => 'before_agreement',
                $existing !== null && $o->customer_id === null => 'no_customer',
                $existing !== null && isset($existing[$o->customer_id]) => 'existing_customer',
                default => null,
            };
            $amount = round((float) $o->order_value, 2);
            $result['orders']++;
            if ($reason === null) {
                $result['eligible_orders']++;
                $eligibleCents += (int) round($amount * 100);
            } else {
                $result['excluded_orders']++;
                $result['excluded_by_reason'][$reason] = ($result['excluded_by_reason'][$reason] ?? 0) + 1;
                if ($reason === 'cancelled') {
                    $result['cancelled_orders']++;
                }
            }
            $result['lines'][] = [
                'order_id' => (int) $o->id, 'order_number' => $o->order_number, 'delivery_date' => substr((string) $o->requested_delivery_date, 0, 10),
                'customer_id' => $o->customer_id ? (int) $o->customer_id : null, 'order_status' => $o->status, 'amount' => $amount,
                'included' => $reason === null, 'reason' => $reason,
            ];
        }
        $result['eligible_amount'] = $eligibleCents / 100;
        $result['amount_due'] = (int) round($eligibleCents * (float) $agreement->commission_rate / 10000, 0, PHP_ROUND_HALF_UP);

        return $result;
    }

    private function orders(int $merchantId, array $window)
    {
        return DeliveryOrder::withoutGlobalScopes()->whereNull('deleted_at')->where('merchant_id', $merchantId)
            ->whereBetween('requested_delivery_date', $window)
            ->orderBy('requested_delivery_date')->orderBy('id')
            ->select(['id', 'order_number', 'requested_delivery_date', 'customer_id', 'status', 'order_value', 'order_created_at', 'created_at']);
    }

    /**
     * Orders and sales per day of a month, for the merchant's own dashboard and Hontal's billing view. Sales = the value
     * of delivered orders; cancelled orders are counted separately.
     *
     * @return array{period: string, days: list<array>, totals: array}
     */
    public static function salesSummary(int $merchantId, string $period): array
    {
        [$first, $last] = self::monthBounds($period);
        $rows = DB::table('delivery_orders')->whereNull('deleted_at')->where('merchant_id', $merchantId)
            ->whereBetween('requested_delivery_date', [$first, $last])
            ->selectRaw("DATE(requested_delivery_date) as d, COUNT(*) as orders,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN status = 'delivered' THEN order_value ELSE 0 END) as sales")
            ->groupByRaw('DATE(requested_delivery_date)')->get()->keyBy(fn ($r) => substr((string) $r->d, 0, 10));

        $days = [];
        $totals = ['orders' => 0, 'completed' => 0, 'cancelled' => 0, 'sales' => 0.0];
        for ($d = CarbonImmutable::parse($first); $d->toDateString() <= $last; $d = $d->addDay()) {
            $r = $rows[$d->toDateString()] ?? null;
            $day = ['date' => $d->toDateString(), 'orders' => (int) ($r->orders ?? 0), 'completed' => (int) ($r->completed ?? 0),
                'cancelled' => (int) ($r->cancelled ?? 0), 'sales' => round((float) ($r->sales ?? 0), 2)];
            foreach (['orders', 'completed', 'cancelled', 'sales'] as $k) {
                $totals[$k] += $day[$k];
            }
            $days[] = $day;
        }
        $totals['sales'] = round($totals['sales'], 2);

        return ['period' => $period, 'days' => $days, 'totals' => $totals];
    }
}
