<?php

namespace App\Services\Billing;

use App\Models\DeliveryOrder;
use App\Models\MerchantAgreement;
use App\Models\Route;
use App\Models\RouteStop;
use App\Models\User;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Whether an order was taken to the customer (delivery) or picked up at the store (pickup). Pickups are not part of the
 * 5% on every delivery order. Every order before pricing v2, and every chat order, starts as delivery. Merchants on the
 * new rule choose it in POS (no preselection); an admin can change it. Every choice and change is logged
 * (order_fulfilment_changes) with who and when, and an order that is in an issued or paid invoice is locked.
 *
 * A store pickup is never routed, assigned to a driver or shown in the driver app, and gets no WhatsApp delivery
 * message. An unfinished order that already has a driver and is changed to pickup leaves the route: its stop is
 * removed, the driver's later stops move up, and the order goes back to pending without a driver.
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

    public function __construct(private readonly OrderService $orders) {}

    /** Refuses to route or assign a store pickup */
    public static function assertDeliverable(DeliveryOrder $order): void
    {
        if ($order->fulfilment === DeliveryOrder::FULFILMENT_PICKUP) {
            throw ValidationException::withMessages(['order' => "Order {$order->order_number} is picked up at the store; it is not assigned to a driver."]);
        }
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
                if ($to === DeliveryOrder::FULFILMENT_PICKUP) {
                    $this->leaveRoute($order, $user);
                }
            }

            return $order->fresh();
        });
    }

    /** An unfinished order with a driver leaves the route; the driver's later stops move up one place */
    private function leaveRoute(DeliveryOrder $order, User $user): void
    {
        if (!in_array($order->status, ['pending', 'assigned', 'in_progress'], true)) {
            return; // delivered, failed or cancelled: the route is history
        }
        $stop = RouteStop::where('order_id', $order->id)->first();
        if ($stop) {
            $assignmentId = $stop->route_assignment_id;
            $stop->delete();
            Route::whereKey($stop->route_id)->where('total_stops', '>', 0)->decrement('total_stops');
            // one stop at a time, lowest first, so the unique stop number never collides
            RouteStop::where('route_assignment_id', $assignmentId)->where('stop_sequence', '>', $stop->stop_sequence)
                ->orderBy('stop_sequence')->get(['id', 'order_id', 'stop_sequence'])
                ->each(function (RouteStop $s) {
                    RouteStop::whereKey($s->id)->update(['stop_sequence' => $s->stop_sequence - 1]);
                    DeliveryOrder::withoutGlobalScopes()->whereKey($s->order_id)->update(['route_sequence' => $s->stop_sequence - 1]);
                });
        }
        if ($stop || $order->driver_id !== null || $order->status !== 'pending') {
            $this->orders->transition($order, 'pending', $user, [
                'driver_id' => null,
                'notes'     => 'Picked up at the store: removed from the driver\'s route',
            ]);
        }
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
