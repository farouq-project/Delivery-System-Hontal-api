<?php

namespace App\Services\Billing;

use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Services\Orders\OrderDriverLog;
use App\Services\WhatsApp\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What an agreement bills for a month, order by order.
 *
 * Revenue share. An order belongs to the month, and to the agreement's days, in which it was delivered (its first
 * delivery: commission_order_snapshots, else delivered_at), in the merchant's time zone. It counts when:
 *   - it was delivered; an order cancelled before delivery never counts, and a delivered order keeps counting when it is
 *     cancelled or refunded afterwards (the refund is the merchant's);
 *   - it was recorded in Hontal on or after the agreement's first day (no back-billing);
 *   - the agreement's customer baseline is locked, and the order's customer is not in it: not one of the baseline's
 *     customer IDs, and no baseline customer has the same phone number (PhoneNumber::toWaId), so a baseline customer
 *     entered again later stays an existing customer;
 *   - its commissionable amount (CommissionableAmount: net products after discount, without delivery fee) is above 0.
 * Commission = round(eligible amount × rate / 100) in whole rupiah.
 *
 * Subscription: the monthly fee prorated by the agreement's days in the month (fee × days ÷ days in the month).
 *
 * Revenue share on every delivery order (commission_basis all_delivery, pricing v2): see calculateAllDelivery(). The
 * rules above stay exactly as they are for agreements on the old basis (new_customers).
 */
class CommissionCalculator
{
    public const REASONS = [
        'cancelled'           => 'Cancelled before delivery',
        'before_agreement'    => 'Recorded before the agreement started',
        'baseline_not_locked' => 'Customer baseline not locked yet',
        'existing_customer'   => 'Customer is in the baseline',
        'no_customer'         => 'No customer or phone on the order',
        'no_amount'           => 'No commissionable amount',
        'picked_up'           => 'Picked up at the store',
        'hontal_kirim'        => 'Hontal Kirim order',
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

    /** A merchant-local date range as [from, until) timestamps in the application's time zone */
    private static function instants(int $merchantId, string $start, string $end): array
    {
        $tz = self::timezone($merchantId);
        $app = config('app.timezone');

        return [CarbonImmutable::parse($start, $tz)->startOfDay()->setTimezone($app)->toDateTimeString(),
            CarbonImmutable::parse($end, $tz)->addDay()->startOfDay()->setTimezone($app)->toDateTimeString()];
    }

    public function calculate(MerchantAgreement $agreement, string $period): array
    {
        if ($agreement->isAllDelivery()) {
            return $this->calculateAllDelivery($agreement, $period);
        }
        $window = self::window($agreement, $period);
        $revenueShare = $agreement->isRevenueShare();
        $result = [
            'period' => $period, 'period_start' => $window[0] ?? null, 'period_end' => $window[1] ?? null,
            'type' => $revenueShare ? 'commission' : 'subscription',
            'commission_rate' => $revenueShare ? (float) $agreement->commission_rate : null,
            'baseline_locked' => $revenueShare ? $agreement->baselineLocked() : null,
            'orders' => 0, 'eligible_orders' => 0, 'eligible_amount' => 0.0, 'cancelled_orders' => 0, 'excluded_orders' => 0,
            'excluded_by_reason' => [], 'amount_due' => 0, 'proration' => null, 'lines' => [],
        ];
        if (!$window) {
            return $result;
        }
        [$from, $until] = self::instants($agreement->merchant_id, $window[0], $window[1]);
        $delivered = DeliveryOrder::withoutGlobalScopes()->whereNull('delivery_orders.deleted_at')
            ->where('delivery_orders.merchant_id', $agreement->merchant_id)
            ->leftJoin('commission_order_snapshots as s', 's.order_id', '=', 'delivery_orders.id')
            ->whereRaw('COALESCE(s.delivered_at, delivery_orders.delivered_at) >= ? AND COALESCE(s.delivered_at, delivery_orders.delivered_at) < ?', [$from, $until])
            ->orderByRaw('COALESCE(s.delivered_at, delivery_orders.delivered_at)')->orderBy('delivery_orders.id')
            ->get(['delivery_orders.id', 'delivery_orders.order_number', 'delivery_orders.customer_id', 'delivery_orders.customer_phone',
                'delivery_orders.status', 'delivery_orders.order_value', 'delivery_orders.order_created_at', 'delivery_orders.created_at',
                DB::raw('COALESCE(s.delivered_at, delivery_orders.delivered_at) as first_delivered_at'),
                's.id as snapshot_id', 's.product_subtotal as s_subtotal', 's.discount as s_discount', 's.delivery_fee as s_fee',
                's.commissionable_amount as s_amount', 's.basis as s_basis']);

        if (!$revenueShare) {
            $days = CarbonImmutable::parse($window[0])->diffInDays(CarbonImmutable::parse($window[1])) + 1;
            $monthDays = CarbonImmutable::parse($window[0])->daysInMonth;
            $result['orders'] = $delivered->count();
            $result['proration'] = ['days' => (int) $days, 'month_days' => $monthDays];
            $result['amount_due'] = (int) round((int) $agreement->monthly_fee * $days / $monthDays, 0, PHP_ROUND_HALF_UP);

            return $result;
        }

        $tz = self::timezone($agreement->merchant_id);
        $recordedFrom = self::instants($agreement->merchant_id, $agreement->starts_on->toDateString(), $agreement->starts_on->toDateString())[0];
        $baselineIds = DB::table('merchant_agreement_customers')->where('agreement_id', $agreement->id)->pluck('customer_id')->flip();
        $baselinePhones = DB::table('merchant_agreement_customers')->where('agreement_id', $agreement->id)->whereNotNull('phone_wa')->pluck('phone_wa')->flip();
        $customerPhones = DB::table('customers')->whereIn('id', $delivered->pluck('customer_id')->filter()->unique())->pluck('phone', 'id');
        $live = CommissionableAmount::forOrders($delivered->whereNull('snapshot_id'));

        $eligibleCents = 0;
        foreach ($delivered as $o) {
            $amount = $o->snapshot_id
                ? ['product_subtotal' => (float) $o->s_subtotal, 'discount' => (float) $o->s_discount, 'delivery_fee' => (float) $o->s_fee,
                    'commissionable_amount' => (float) $o->s_amount, 'basis' => $o->s_basis]
                : $live[$o->id];
            $phone = PhoneNumber::toWaId($customerPhones[$o->customer_id] ?? null) ?? PhoneNumber::toWaId($o->customer_phone);
            $reason = match (true) {
                (string) ($o->order_created_at ?? $o->created_at) < $recordedFrom => 'before_agreement',
                !$agreement->baselineLocked() => 'baseline_not_locked',
                $o->customer_id !== null && isset($baselineIds[$o->customer_id]) => 'existing_customer',
                $phone !== null && isset($baselinePhones[$phone]) => 'existing_customer',
                $o->customer_id === null && $phone === null => 'no_customer',
                $amount['commissionable_amount'] <= 0 => 'no_amount',
                default => null,
            };
            $this->addLine($result, $o, CarbonImmutable::parse($o->first_delivered_at, config('app.timezone'))->setTimezone($tz)->toDateString(), $amount, $reason);
            if ($reason === null) {
                $eligibleCents += (int) round($amount['commissionable_amount'] * 100);
            }
        }

        // Cancelled before delivery: listed for the record, never counted
        $cancelled = DeliveryOrder::withoutGlobalScopes()->whereNull('delivery_orders.deleted_at')
            ->where('delivery_orders.merchant_id', $agreement->merchant_id)->where('status', 'cancelled')->whereNull('delivered_at')
            ->whereNotExists(fn ($q) => $q->from('commission_order_snapshots')->whereColumn('commission_order_snapshots.order_id', 'delivery_orders.id'))
            ->whereBetween('requested_delivery_date', $window)->orderBy('requested_delivery_date')->orderBy('id')
            ->get(['id', 'order_number', 'customer_id', 'status', 'order_value', 'requested_delivery_date']);
        foreach ($cancelled as $o) {
            $this->addLine($result, $o, substr((string) $o->requested_delivery_date, 0, 10),
                ['product_subtotal' => 0.0, 'discount' => 0.0, 'delivery_fee' => 0.0, 'commissionable_amount' => 0.0, 'basis' => null], 'cancelled');
        }

        $result['eligible_amount'] = $eligibleCents / 100;
        $result['amount_due'] = (int) round($eligibleCents * (float) $agreement->commission_rate / 10000, 0, PHP_ROUND_HALF_UP);

        return $result;
    }

    /**
     * Revenue share on every delivery order (pricing v2). The same month, first-delivery snapshot and amount rules as the
     * old basis, without a customer baseline: old and new customers count alike, and an order without a customer counts
     * when it was delivered and has a value. Not counted:
     *   - cancelled before delivery (listed for the record);
     *   - picked up at the store (fulfilment pickup);
     *   - Hontal Kirim orders;
     *   - recorded in Hontal before the agreement's first day;
     *   - no commissionable amount (the delivery fee alone never counts).
     * A counted order that has no driver is flagged needs_check ("perlu dicek"): it may have been picked up, but it is
     * only excluded once someone marks it as picked up. A pickup or cancelled order that once had a driver is flagged
     * too (for Hontal to check; it stays excluded). Cancelled orders carry the value they would have had, so the
     * invoice can show how many pickups and cancelled orders there were and what they were worth.
     */
    private function calculateAllDelivery(MerchantAgreement $agreement, string $period): array
    {
        $window = self::window($agreement, $period);
        $result = [
            'period' => $period, 'period_start' => $window[0] ?? null, 'period_end' => $window[1] ?? null,
            'type' => 'commission', 'commission_basis' => MerchantAgreement::BASIS_ALL_DELIVERY,
            'commission_rate' => (float) $agreement->commission_rate, 'baseline_locked' => null,
            'orders' => 0, 'eligible_orders' => 0, 'eligible_amount' => 0.0, 'cancelled_orders' => 0, 'excluded_orders' => 0,
            'excluded_by_reason' => [], 'excluded_value_by_reason' => [], 'needs_check' => 0, 'needs_check_had_driver' => 0,
            'amount_due' => 0, 'proration' => null, 'lines' => [],
        ];
        if (!$window) {
            return $result;
        }
        [$from, $until] = self::instants($agreement->merchant_id, $window[0], $window[1]);
        $delivered = DeliveryOrder::withoutGlobalScopes()->whereNull('delivery_orders.deleted_at')
            ->where('delivery_orders.merchant_id', $agreement->merchant_id)
            ->leftJoin('commission_order_snapshots as s', 's.order_id', '=', 'delivery_orders.id')
            ->whereRaw('COALESCE(s.delivered_at, delivery_orders.delivered_at) >= ? AND COALESCE(s.delivered_at, delivery_orders.delivered_at) < ?', [$from, $until])
            ->orderByRaw('COALESCE(s.delivered_at, delivery_orders.delivered_at)')->orderBy('delivery_orders.id')
            ->get(['delivery_orders.id', 'delivery_orders.order_number', 'delivery_orders.customer_id', 'delivery_orders.status',
                'delivery_orders.order_value', 'delivery_orders.order_created_at', 'delivery_orders.created_at', 'delivery_orders.driver_id',
                'delivery_orders.delivery_type', 'delivery_orders.fulfilment',
                DB::raw('COALESCE(s.delivered_at, delivery_orders.delivered_at) as first_delivered_at'),
                's.id as snapshot_id', 's.product_subtotal as s_subtotal', 's.discount as s_discount', 's.delivery_fee as s_fee',
                's.commissionable_amount as s_amount', 's.basis as s_basis']);

        $tz = self::timezone($agreement->merchant_id);
        $recordedFrom = self::instants($agreement->merchant_id, $agreement->starts_on->toDateString(), $agreement->starts_on->toDateString())[0];
        $live = CommissionableAmount::forOrders($delivered->whereNull('snapshot_id'));

        $eligibleCents = 0;
        foreach ($delivered as $o) {
            $amount = $o->snapshot_id
                ? ['product_subtotal' => (float) $o->s_subtotal, 'discount' => (float) $o->s_discount, 'delivery_fee' => (float) $o->s_fee,
                    'commissionable_amount' => (float) $o->s_amount, 'basis' => $o->s_basis]
                : $live[$o->id];
            $reason = match (true) {
                $o->fulfilment === DeliveryOrder::FULFILMENT_PICKUP => 'picked_up',
                $o->delivery_type === 'hontal_kirim' => 'hontal_kirim',
                (string) ($o->order_created_at ?? $o->created_at) < $recordedFrom => 'before_agreement',
                $amount['commissionable_amount'] <= 0 => 'no_amount',
                default => null,
            };
            $needsCheck = $reason === null && $o->driver_id === null;
            $this->addLine($result, $o, CarbonImmutable::parse($o->first_delivered_at, config('app.timezone'))->setTimezone($tz)->toDateString(), $amount, $reason);
            $result['lines'][array_key_last($result['lines'])]['needs_check'] = $needsCheck;
            $result['needs_check'] += $needsCheck ? 1 : 0;
            if ($reason === null) {
                $eligibleCents += (int) round($amount['commissionable_amount'] * 100);
            }
        }

        $cancelled = DeliveryOrder::withoutGlobalScopes()->whereNull('delivery_orders.deleted_at')
            ->where('delivery_orders.merchant_id', $agreement->merchant_id)->where('status', 'cancelled')->whereNull('delivered_at')
            ->whereNotExists(fn ($q) => $q->from('commission_order_snapshots')->whereColumn('commission_order_snapshots.order_id', 'delivery_orders.id'))
            ->whereBetween('requested_delivery_date', $window)->orderBy('requested_delivery_date')->orderBy('id')
            ->get(['id', 'order_number', 'customer_id', 'status', 'order_value', 'requested_delivery_date']);
        $cancelledAmounts = CommissionableAmount::forOrders($cancelled);
        foreach ($cancelled as $o) {
            $this->addLine($result, $o, substr((string) $o->requested_delivery_date, 0, 10), $cancelledAmounts[$o->id], 'cancelled');
            $result['lines'][array_key_last($result['lines'])]['needs_check'] = false;
        }

        // Pickups and cancelled orders that once had a driver: "perlu dicek" for Hontal (never charged automatically)
        $watch = collect($result['lines'])->whereIn('reason', ['picked_up', 'cancelled'])->pluck('order_id')->all();
        $history = OrderDriverLog::history($watch);
        foreach ($result['lines'] as $i => $line) {
            if (in_array($line['reason'], ['picked_up', 'cancelled'], true) && ($history[$line['order_id']]['had_driver'] ?? false)) {
                $result['lines'][$i]['needs_check'] = true;
                $result['needs_check_had_driver']++;
            }
            if (!$line['included']) {
                $result['excluded_value_by_reason'][$line['reason']] = round(($result['excluded_value_by_reason'][$line['reason']] ?? 0) + $line['amount'], 2);
            }
        }

        $result['eligible_amount'] = $eligibleCents / 100;
        $result['amount_due'] = (int) round($eligibleCents * (float) $agreement->commission_rate / 10000, 0, PHP_ROUND_HALF_UP);

        return $result;
    }

    private function addLine(array &$result, $o, string $day, array $amount, ?string $reason): void
    {
        $result['orders']++;
        if ($reason === null) {
            $result['eligible_orders']++;
        } else {
            $result['excluded_orders']++;
            $result['excluded_by_reason'][$reason] = ($result['excluded_by_reason'][$reason] ?? 0) + 1;
            if ($reason === 'cancelled') {
                $result['cancelled_orders']++;
            }
        }
        $result['lines'][] = [
            'order_id' => (int) $o->id, 'order_number' => $o->order_number, 'delivery_date' => $day,
            'customer_id' => $o->customer_id ? (int) $o->customer_id : null, 'order_status' => $o->status,
            'product_subtotal' => round((float) $amount['product_subtotal'], 2), 'discount' => round((float) $amount['discount'], 2),
            'delivery_fee' => round((float) $amount['delivery_fee'], 2), 'amount' => round((float) $amount['commissionable_amount'], 2),
            'basis' => $amount['basis'], 'included' => $reason === null, 'reason' => $reason,
        ];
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
