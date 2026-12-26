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
 * 5% on every delivery order. Every order starts as delivery (POS, chat and admin orders alike); an admin can change it
 * on the order. Every choice and change is logged
 * (order_fulfilment_changes) with who and when, and an order that is in an issued or paid invoice is locked.
 *
 * A store pickup is never routed, assigned to a driver or shown in the driver app, and gets no WhatsApp delivery
 * message. An unfinished order that already has a driver and is changed to pickup leaves the route: its stop is
 * removed, the driver's later stops move up, and the order goes back to pending without a driver.
 */
class OrderFulfilment
{
    public const VALUES = [DeliveryOrder::FULFILMENT_DELIVERY, DeliveryOrder::FULFILMENT_PICKUP];

    /** POS sales in the store (walk-in) for a merchant on the new rule: hidden unless Hontal turns this on */
    public const WALK_IN_FEATURE = 'pos_walk_in';

    /**
     * A merchant on the new rule: it has a revenue-share agreement on every delivery order that is not over (draft
     * included, so it applies from onboarding). Merchants on the old rule keep their POS and orders as they are.
     */
    public static function onAllDeliveryRule(int $merchantId): bool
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

    public function __construct(private readonly OrderService $orders) {}

    public const MSG_HAS_DRIVER = 'Order sudah diberikan ke driver. Lepas driver dulu untuk mengubah.';

    public const MSG_DEPARTED = 'Driver sudah berangkat dengan order ini, jadi driver tidak bisa dilepas lagi.';

    public const MSG_FINISHED = 'Order sudah terkirim atau selesai, jadi tidak bisa diubah lagi.';

    /**
     * Why an order on the new rule cannot be marked "ambil di toko" now (null = it can): in an issued invoice, given to a
     * driver (take the driver back first), the driver already left with it, or finished.
     */
    public static function pickupLock(DeliveryOrder $order): ?string
    {
        return match (true) {
            self::lockingInvoice($order->id) !== null => 'invoice',
            in_array($order->status, ['delivered', 'failed', 'cancelled'], true) => 'finished',
            $order->status === 'in_progress' => 'departed',
            $order->driver_id !== null || $order->status === 'assigned' => 'driver',
            $order->status !== 'pending' => 'finished',
            default => null,
        };
    }

    /** New rule: a driver can only be taken back before "berangkat", and never from a finished order */
    public static function assertReleasable(DeliveryOrder $order): void
    {
        if (!self::onAllDeliveryRule((int) $order->merchant_id)) {
            return; // the old rule: as before
        }
        if ($order->status === 'in_progress') {
            throw ValidationException::withMessages(['order' => "{$order->order_number}: " . self::MSG_DEPARTED]);
        }
        if (in_array($order->status, ['delivered', 'failed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['order' => "{$order->order_number}: " . self::MSG_FINISHED]);
        }
    }

    /** The driver the order last had (from the driver log), for the record of a change to "ambil di toko" */
    private static function lastDriver(DeliveryOrder $order): ?int
    {
        return $order->driver_id ? (int) $order->driver_id
            : (DB::table('order_driver_events')->where('order_id', $order->id)->whereNotNull('previous_driver_id')->orderByDesc('id')->value('previous_driver_id')
                ?? DB::table('order_driver_events')->where('order_id', $order->id)->whereNotNull('driver_id')->orderByDesc('id')->value('driver_id'));
    }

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
            $newRule = self::onAllDeliveryRule((int) $order->merchant_id);
            $from = $order->fulfilment ?? DeliveryOrder::FULFILMENT_DELIVERY;
            if ($to === DeliveryOrder::FULFILMENT_PICKUP && $from !== $to && $newRule && ($lock = self::pickupLock($order))) {
                // The new rule: only an order without a driver that has not left or finished
                throw ValidationException::withMessages(['fulfilment' => match ($lock) {
                    'departed' => self::MSG_DEPARTED, 'driver' => self::MSG_HAS_DRIVER, default => self::MSG_FINISHED,
                }]);
            }
            if ($from !== $to) {
                $previous = $to === DeliveryOrder::FULFILMENT_PICKUP ? self::lastDriver($order) : null;
                $order->forceFill(['fulfilment' => $to])->save();
                self::log($order, $from, $to, 'admin', $user, $previous);
                if ($to === DeliveryOrder::FULFILMENT_PICKUP && !$newRule) {
                    $this->leaveRoute($order, $user); // the old rule as it was; the new rule never gets here with a driver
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
            ->leftJoin('drivers as d', 'd.id', '=', 'c.previous_driver_id')
            ->where('c.order_id', $orderId)->orderByDesc('c.id')
            ->get(['c.from_value', 'c.to_value', 'c.source', 'c.created_at', 'u.name as user', 'd.driver_name as previous_driver'])
            ->map(fn ($c) => ['from' => $c->from_value, 'to' => $c->to_value, 'source' => $c->source, 'user' => $c->user,
                'previous_driver' => $c->previous_driver,
                'at' => CarbonImmutable::parse($c->created_at, config('app.timezone'))->toIso8601String()])
            ->all();
    }

    private static function log(DeliveryOrder $order, ?string $from, string $to, string $source, ?User $user, ?int $previousDriver = null): void
    {
        DB::table('order_fulfilment_changes')->insert([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'from_value' => $from, 'to_value' => $to,
            'source' => $source, 'user_id' => $user?->id, 'previous_driver_id' => $previousDriver, 'created_at' => now(),
        ]);
    }
}
