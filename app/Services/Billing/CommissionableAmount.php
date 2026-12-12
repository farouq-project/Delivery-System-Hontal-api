<?php

namespace App\Services\Billing;

use App\Models\DeliveryOrder;
use App\Models\MerchantAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * An order's commissionable amount: net product sales after discounts, without the delivery fee, the same way for
 * every channel:
 *   - POS: the POS transaction's subtotal − discount (its delivery fee is left out);
 *   - WhatsApp chat order: the sum of its priced product lines (chat orders carry no discount or delivery fee);
 *   - order entered by the admin: the order value as entered (the order form has no delivery-fee or discount field,
 *     so the value entered is the products' value).
 * When an order is first delivered under an active revenue-share agreement the amount is stored
 * (commission_order_snapshots), so a later cancellation, refund or edit does not change what was delivered.
 */
class CommissionableAmount
{
    /**
     * @param  iterable<object{id: int, order_value: mixed}>  $orders
     * @return array<int, array{product_subtotal: float, discount: float, delivery_fee: float, commissionable_amount: float, basis: string}>
     */
    public static function forOrders(iterable $orders): array
    {
        $orders = collect($orders);
        $ids = $orders->pluck('id')->all();
        if (!$ids) {
            return [];
        }
        $pos = DB::table('pos_transactions')->whereIn('delivery_order_id', $ids)
            ->get(['delivery_order_id', 'subtotal', 'discount', 'delivery_fee'])->keyBy('delivery_order_id');
        $chat = DB::table('order_line_items')->whereIn('delivery_order_id', $ids)->where('source', 'chat')
            ->groupBy('delivery_order_id')
            ->selectRaw('delivery_order_id, SUM(line_total) as total, SUM(CASE WHEN line_total IS NULL THEN 1 ELSE 0 END) as unpriced')
            ->get()->keyBy('delivery_order_id');

        $out = [];
        foreach ($orders as $o) {
            if ($p = $pos[$o->id] ?? null) {
                $subtotal = round((float) $p->subtotal, 2);
                $discount = round((float) $p->discount, 2);
                $out[$o->id] = ['product_subtotal' => $subtotal, 'discount' => $discount, 'delivery_fee' => round((float) $p->delivery_fee, 2),
                    'commissionable_amount' => max(0.0, round($subtotal - $discount, 2)), 'basis' => 'pos'];
            } elseif (($c = $chat[$o->id] ?? null) && (int) $c->unpriced === 0) {
                $total = round((float) $c->total, 2);
                $out[$o->id] = ['product_subtotal' => $total, 'discount' => 0.0, 'delivery_fee' => 0.0, 'commissionable_amount' => $total, 'basis' => 'chat'];
            } else {
                $value = round((float) $o->order_value, 2);
                $out[$o->id] = ['product_subtotal' => $value, 'discount' => 0.0, 'delivery_fee' => 0.0, 'commissionable_amount' => $value, 'basis' => 'order_value'];
            }
        }

        return $out;
    }

    /** Stores the amount the first time an order is delivered while its merchant has an active revenue-share agreement */
    public static function snapshotOnDelivery(DeliveryOrder $order): void
    {
        if ($order->status !== 'delivered' || !self::revenueShareActive((int) $order->merchant_id)) {
            return;
        }
        if (DB::table('commission_order_snapshots')->where('order_id', $order->id)->exists()) {
            return; // the first delivery counts
        }
        $amount = self::forOrders([$order])[$order->id];
        DB::table('commission_order_snapshots')->insertOrIgnore($amount + [
            'order_id' => $order->id, 'merchant_id' => $order->merchant_id, 'customer_id' => $order->customer_id,
            'delivered_at' => $order->delivered_at ?? now(), 'created_at' => now(),
        ]);
    }

    /** Whether the merchant has a revenue-share agreement in force today (cached for a minute; plain bool) */
    public static function revenueShareActive(int $merchantId): bool
    {
        return (bool) Cache::remember(self::cacheKey($merchantId), 60, function () use ($merchantId) {
            $today = CarbonImmutable::now(CommissionCalculator::timezone($merchantId))->toDateString();

            return MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $merchantId)
                ->where('model', MerchantAgreement::MODEL_REVENUE_SHARE)->where('status', 'active')
                ->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
                ->exists();
        });
    }

    public static function forgetCache(int $merchantId): void
    {
        Cache::forget(self::cacheKey($merchantId));
    }

    private static function cacheKey(int $merchantId): string
    {
        return "billing:revenue-share-active:{$merchantId}";
    }
}
