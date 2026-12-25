<?php

namespace App\Services\Billing;

use App\Models\DeliveryOrder;
use App\Models\MerchantAgreement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Whether an order was taken to the customer (delivery) or picked up at the store (pickup). Pickups are not part of the
 * 5% on every delivery order. Every order before pricing v2, and every chat order, starts as delivery. Merchants on the
 * new rule choose it in POS (no preselection); an admin can change it. Every choice and change is logged
 * (order_fulfilment_changes) with who and when, and an order that is in an issued or paid invoice is locked.
 */
class OrderFulfilment
{
    public const VALUES = [DeliveryOrder::FULFILMENT_DELIVERY, DeliveryOrder::FULFILMENT_PICKUP];

    /**
     * A merchant on the new rule: it has a revenue-share agreement on every delivery order that is not over (draft
     * included, so the cashier already chooses during onboarding). Merchants on the old rule keep their POS as it is.
     */
    public static function requiresChoice(int $merchantId): bool
    {
        $today = CarbonImmutable::now(CommissionCalculator::timezone($merchantId))->toDateString();

        return MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $merchantId)
            ->where('model', MerchantAgreement::MODEL_REVENUE_SHARE)->where('commission_basis', MerchantAgreement::BASIS_ALL_DELIVERY)
            ->whereIn('status', ['draft', 'active'])->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->exists();
    }

    /** The number of the issued or paid invoice that holds the order, or null */
    public static function lockingInvoice(int $orderId): ?string
    {
        return DB::table('billing_invoice_lines as l')->join('billing_invoices as i', 'i.id', '=', 'l.invoice_id')
            ->where('l.order_id', $orderId)->where('i.status', '!=', 'void')->value('i.number');
    }

    /** The cashier's choice when the order is created in POS */
    public static function recordChoice(DeliveryOrder $order, User $user): void
    {
        self::log($order, null, $order->fulfilment ?? DeliveryOrder::FULFILMENT_DELIVERY, 'pos', $user);
    }

    public function change(DeliveryOrder $order, string $to, User $user): DeliveryOrder
    {
        if (!in_array($to, self::VALUES, true)) {
            throw ValidationException::withMessages(['fulfilment' => 'Choose delivery or pickup.']);
        }

        return DB::transaction(function () use ($order, $to, $user) {
            $order = DeliveryOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            if ($number = self::lockingInvoice($order->id)) {
                throw ValidationException::withMessages(['fulfilment' => "This order is in invoice {$number}; it can no longer be changed."]);
            }
            if ($to === DeliveryOrder::FULFILMENT_PICKUP && $order->delivery_type === 'hontal_kirim') {
                throw ValidationException::withMessages(['fulfilment' => 'A Hontal Kirim order is always delivered.']);
            }
            $from = $order->fulfilment ?? DeliveryOrder::FULFILMENT_DELIVERY;
            if ($from !== $to) {
                $order->forceFill(['fulfilment' => $to])->save();
                self::log($order, $from, $to, 'admin', $user);
            }

            return $order;
        });
    }

    /** @return list<array{from: ?string, to: string, source: string, user: ?string, at: string}> newest first */
    public static function history(int $orderId): array
    {
        return DB::table('order_fulfilment_changes as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.order_id', $orderId)->orderByDesc('c.id')
            ->get(['c.from_value', 'c.to_value', 'c.source', 'c.created_at', 'u.name as user'])
            ->map(fn ($c) => ['from' => $c->from_value, 'to' => $c->to_value, 'source' => $c->source, 'user' => $c->user,
                'at' => CarbonImmutable::parse($c->created_at, config('app.timezone'))->toIso8601String()])
            ->all();
    }

    private static function log(DeliveryOrder $order, ?string $from, string $to, string $source, ?User $user): void
    {
        DB::table('order_fulfilment_changes')->insert([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'from_value' => $from, 'to_value' => $to,
            'source' => $source, 'user_id' => $user?->id, 'created_at' => now(),
        ]);
    }
}
