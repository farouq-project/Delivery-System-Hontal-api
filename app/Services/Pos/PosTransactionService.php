<?php

namespace App\Services\Pos;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Depot;
use App\Models\MerchantCashier;
use App\Models\MerchantFeature;
use App\Models\MerchantPaymentMethod;
use App\Models\MerchantSubscription;
use App\Models\PlatformSetting;
use App\Models\PosTransaction;
use App\Models\PosTransactionItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Services\Billing\OrderFulfilment;
use App\Services\Geocoding\GoogleGeocodingService;
use App\Services\KirimBatchService;
use App\Services\KirimCreditService;
use App\Services\Orders\OrderLines;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Creates a POS sale: line items priced server-side, payment and change, stock deducted
 * through InventoryService, all in one DB transaction.
 *
 * A delivery sale also creates a normal delivery_orders row so the existing dispatch flow
 * handles it. The Sistem and Kirim order-creation rules are copied from
 * OrderController::store and KirimOrderController::store rather than shared, because both
 * of those controllers are frozen and must keep behaving exactly as they do today.
 */
class PosTransactionService
{
    private const FALLBACK_PAYMENT_KEYS = ['cash', 'transfer', 'qris', 'bayar_di_toko'];

    // Legal values of the delivery_orders.payment_method ENUM. A POS method outside this set
    // (e.g. 'edc') is still recorded on the POS transaction but left null on the order.
    private const ORDER_PAYMENT_ENUM = ['cash', 'transfer', 'qris', 'bayar_di_toko'];

    // Same service-area centre as KirimOrderController.
    private const BANDUNG_LAT = -6.9175;
    private const BANDUNG_LNG = 107.6191;

    // Mirrors the role list on the existing kirim/orders route — kasir is excluded there.
    private const KIRIM_ROLES = ['super_admin', 'developer', 'merchant_owner', 'merchant_ops'];

    public function __construct(
        private readonly InventoryService       $inventory,
        private readonly GoogleGeocodingService $geocoder,
        private readonly KirimBatchService      $batchService,
        private readonly KirimCreditService     $creditService,
    ) {}

    /**
     * @return array{transaction: PosTransaction, warnings: array<int, array<string, mixed>>}
     */
    /** Stored as the address of a store pickup entered without one (the column is required) */
    public const PICKUP_ADDRESS = 'Ambil di toko';

    public function create(User $user, array $data): array
    {
        $merchantId = $user->merchant_id;
        $isDelivery = $data['type'] === PosTransaction::TYPE_DELIVERY;

        $this->validatePaymentMethod($merchantId, $data['payment_method']);
        $cashierName = $this->validateCashier($merchantId, $data['cashier_name'] ?? null);

        // Everything that can reject the request or call an external service runs before the
        // DB transaction opens, so no row locks are held during a geocoding HTTP call.
        $delivery = $isDelivery ? $this->prepareDelivery($user, $data) : null;

        return DB::transaction(function () use ($user, $merchantId, $data, $isDelivery, $delivery, $cashierName) {
            $lines = $this->buildLines($merchantId, $data['items']);

            $subtotal    = round(array_sum(array_column($lines, 'subtotal')), 2);
            $discount    = round((float) ($data['discount'] ?? 0), 2);
            $deliveryFee = $isDelivery ? round((float) ($data['delivery_fee'] ?? 0), 2) : 0.0;

            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => ['Discount cannot exceed the subtotal.']]);
            }

            $total = round($subtotal - $discount + $deliveryFee, 2);
            [$amountPaid, $change] = $this->resolvePayment($data, $total, $isDelivery);

            $order = null;
            if ($isDelivery) {
                $order = $delivery['delivery_type'] === 'hontal_kirim'
                    ? $this->createKirimOrder($user, $delivery, $lines, $total, $data['payment_method'])
                    : $this->createSistemOrder($user, $delivery, $lines, $total, $data['payment_method'], $cashierName);
                if ($delivery['fulfilment'] !== null) {
                    if ($delivery['fulfilment'] !== DeliveryOrder::FULFILMENT_DELIVERY) {
                        $order->forceFill(['fulfilment' => $delivery['fulfilment']])->save();
                    }
                    OrderFulfilment::recordChoice($order, $user);
                }
            }

            $transaction = PosTransaction::create([
                'ulid'               => (string) Str::ulid(),
                'merchant_id'        => $merchantId,
                'transaction_number' => $this->nextPosNumber($merchantId),
                'type'               => $data['type'],
                'status'             => 'completed',
                'delivery_order_id'  => $order?->id,
                'customer_id'        => $delivery['customer_id'] ?? null,
                'customer_name'      => $delivery['customer_name'] ?? null,
                'customer_phone'     => $delivery['customer_phone'] ?? null,
                'subtotal'           => $subtotal,
                'discount'           => $discount,
                'delivery_fee'       => $deliveryFee,
                'total'              => $total,
                'payment_method'     => $data['payment_method'],
                'amount_paid'        => $amountPaid,
                'change_amount'      => $change,
                'cashier_name'       => $cashierName,
                'notes'              => $data['notes'] ?? null,
                'created_by'         => $user->id,
                'completed_at'       => now(),
            ]);

            $warnings = [];
            foreach ($lines as $line) {
                PosTransactionItem::create([
                    'pos_transaction_id'  => $transaction->id,
                    'merchant_id'         => $merchantId,
                    'product_id'          => $line['product']->id,
                    'product_unit_id'     => $line['unit']->id,
                    'name_snapshot'       => $line['product']->name,
                    'sku_snapshot'        => $line['product']->sku,
                    'unit_label_snapshot' => $line['unit']->unit_label,
                    'conversion_snapshot' => $line['conversion'],
                    'qty'                 => $line['qty'],
                    'qty_base'            => $line['qty_base'],
                    'unit_price'          => $line['unit_price'],
                    'unit_cost'           => $line['unit_cost'],
                    'subtotal'            => $line['subtotal'],
                ]);

                $movement = $this->inventory->recordSale($line['product'], $line['unit'], $line['qty'], $transaction->id, $user->id);

                if ((float) $movement->stock_after < 0) {
                    $warnings[] = [
                        'product_id'   => $line['product']->id,
                        'product_name' => $line['product']->name,
                        'stock_after'  => (float) $movement->stock_after,
                        'base_unit'    => $line['product']->base_unit,
                    ];
                }
            }

            return [
                'transaction' => $transaction->load(['items', 'deliveryOrder:id,order_number,status,delivery_type']),
                'warnings'    => $warnings,
            ];
        });
    }

    /**
     * Locks every product in the cart (ordered by id, so two concurrent sales can't deadlock)
     * and prices each line from the unit's current selling price — never from the client.
     */
    private function buildLines(int $merchantId, array $items): array
    {
        $unitIds = array_map(fn ($i) => (int) $i['product_unit_id'], $items);

        $units = ProductUnit::where('merchant_id', $merchantId)
            ->whereIn('id', $unitIds)
            ->get()
            ->keyBy('id');

        foreach ($items as $idx => $item) {
            $unit = $units->get((int) $item['product_unit_id']);
            if (!$unit || !$unit->is_active) {
                throw ValidationException::withMessages(["items.{$idx}.product_unit_id" => ['This unit is not available.']]);
            }
        }

        $productIds = $units->pluck('product_id')->unique()->sort()->values()->all();
        $products = Product::where('merchant_id', $merchantId)
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lines = [];
        foreach ($items as $idx => $item) {
            $unit    = $units->get((int) $item['product_unit_id']);
            $product = $products->get($unit->product_id);

            if (!$product || !$product->is_active) {
                throw ValidationException::withMessages(["items.{$idx}.product_unit_id" => ['This product is not available.']]);
            }

            $qty        = round((float) $item['qty'], 3);
            $conversion = (float) $unit->conversion_to_base;
            $unitPrice  = round((float) $unit->selling_price, 2);
            $unitCost   = $product->default_cost !== null
                ? round((float) $product->default_cost * $conversion, 2)
                : null;

            $lines[] = [
                'product'    => $product,
                'unit'       => $unit,
                'qty'        => $qty,
                'conversion' => $conversion,
                'qty_base'   => round($qty * $conversion, 3),
                'unit_price' => $unitPrice,
                'unit_cost'  => $unitCost,
                'subtotal'   => round($qty * $unitPrice, 2),
            ];
        }

        return $lines;
    }

    /** @return array{0: ?float, 1: ?float} [amount_paid, change_amount] */
    private function resolvePayment(array $data, float $total, bool $isDelivery): array
    {
        $method = $data['payment_method'];
        $paid   = array_key_exists('amount_paid', $data) && $data['amount_paid'] !== null
            ? round((float) $data['amount_paid'], 2)
            : null;

        if ($paid === null) {
            if (!$isDelivery && $method === 'cash') {
                throw ValidationException::withMessages(['amount_paid' => ['Enter the amount the customer paid.']]);
            }
            // Walk-in non-cash is paid exactly; a delivery with no amount is collected on delivery.
            return $isDelivery ? [null, null] : [$total, 0.0];
        }

        if ($method === 'cash') {
            if ($paid < $total) {
                throw ValidationException::withMessages(['amount_paid' => ['Amount paid is less than the total.']]);
            }
            return [$paid, round($paid - $total, 2)];
        }

        return [$total, 0.0];
    }

    private function validatePaymentMethod(int $merchantId, string $method): void
    {
        $allowed = MerchantPaymentMethod::keysForMerchant($merchantId) ?: self::FALLBACK_PAYMENT_KEYS;

        if (!in_array($method, $allowed, true)) {
            throw ValidationException::withMessages(['payment_method' => ['This payment method is not enabled.']]);
        }
    }

    /** Same rule as OrderController::store: must match a configured cashier when any exist. */
    private function validateCashier(int $merchantId, ?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $names = MerchantCashier::namesForMerchant($merchantId);
        if (!empty($names) && !in_array($name, $names, true)) {
            throw ValidationException::withMessages(['cashier_name' => ['Unknown cashier.']]);
        }

        return Str::limit($name, 100, '');
    }

    /**
     * Resolves and validates everything a delivery sale needs before the transaction opens.
     * Sistem rules mirror OrderController::store; Kirim rules mirror KirimOrderController::store.
     */
    private function prepareDelivery(User $user, array $data): array
    {
        $merchantId = $user->merchant_id;
        $type       = $data['delivery_type'] ?? 'merchant_managed';

        $customerId    = $data['customer_id'] ?? null;
        $customerName  = $data['customer_name'] ?? null;
        $customerPhone = $data['customer_phone'] ?? null;

        if ($customerId) {
            $customer = Customer::where('merchant_id', $merchantId)->find($customerId);
            if (!$customer) {
                throw ValidationException::withMessages(['customer_id' => ['Customer not found.']]);
            }
            $customerName  = $customerName  ?: $customer->customer_name;
            $customerPhone = $customerPhone ?: $customer->phone;
        }

        if (empty($customerName)) {
            throw ValidationException::withMessages(['customer_name' => ['Customer name is required.']]);
        }
        $pickup = ($data['fulfilment'] ?? null) === DeliveryOrder::FULFILMENT_PICKUP;
        if (empty($data['delivery_address']) && !$pickup) {
            throw ValidationException::withMessages(['delivery_address' => ['Delivery address is required.']]);
        }

        $lat = $data['delivery_latitude'] ?? null;
        $lng = $data['delivery_longitude'] ?? null;

        // Pricing v2: a merchant on the new rule must say whether the order is delivered or picked up (nothing preselected)
        $fulfilment = $data['fulfilment'] ?? null;
        if ($fulfilment === null && OrderFulfilment::requiresChoice($merchantId)) {
            throw ValidationException::withMessages(['fulfilment' => ['Choose: delivered or picked up at the store.']]);
        }
        if ($fulfilment === DeliveryOrder::FULFILMENT_PICKUP && $type === 'hontal_kirim') {
            throw ValidationException::withMessages(['fulfilment' => ['A Hontal Kirim order is always delivered.']]);
        }

        $prepared = [
            'delivery_type'            => $type,
            'customer_id'              => $customerId,
            'customer_name'            => $customerName,
            'customer_phone'           => $customerPhone,
            'delivery_address'         => ($data['delivery_address'] ?? null) ?: self::PICKUP_ADDRESS, // a pickup without an address
            'delivery_latitude'        => $lat,
            'delivery_longitude'       => $lng,
            'delivery_notes'           => $data['delivery_notes'] ?? null,
            'requested_delivery_date'  => $data['requested_delivery_date'] ?? null,
            'requested_delivery_start' => $data['requested_delivery_start'] ?? null,
            'requested_delivery_end'   => $data['requested_delivery_end'] ?? null,
            'fulfilment'               => $fulfilment,
        ];

        if ($type === 'hontal_kirim') {
            if (!in_array($user->role, self::KIRIM_ROLES, true)) {
                throw new HttpException(403, 'Your role cannot create Hontal Kirim orders.');
            }
            return $this->prepareKirim($merchantId, $data, $prepared);
        }

        if (($lat === null || $lng === null) && !empty($prepared['delivery_address']) && !$pickup) {
            $geo = $this->geocoder->geocode($prepared['delivery_address']);
            if ($geo) {
                $prepared['delivery_latitude']  = $geo['latitude'];
                $prepared['delivery_longitude'] = $geo['longitude'];
            }
        }

        return $prepared;
    }

    private function prepareKirim(int $merchantId, array $data, array $prepared): array
    {
        $hasKirim = MerchantFeature::where('merchant_id', $merchantId)
            ->where('feature', 'hontal_kirim')
            ->where('is_enabled', true)
            ->exists();

        if (!$hasKirim) {
            throw new HttpException(403, 'Hontal Kirim is not enabled for this merchant.');
        }

        if (!$this->creditService->canCreateOrder($merchantId)) {
            throw ValidationException::withMessages([
                'delivery_type' => ['Insufficient Kirim credit. Top up to create new orders.'],
            ]);
        }

        if ($prepared['delivery_latitude'] === null || $prepared['delivery_longitude'] === null) {
            throw ValidationException::withMessages([
                'delivery_latitude' => ['Kirim delivery needs map coordinates for the address.'],
            ]);
        }

        $depot = empty($data['depot_id']) ? null : Depot::where('merchant_id', $merchantId)
            ->where('id', $data['depot_id'])
            ->where('is_active', true)
            ->first();

        if (!$depot) {
            throw ValidationException::withMessages(['depot_id' => ['Depot not found or inactive.']]);
        }

        $radiusKm = (float) (PlatformSetting::where('key', 'kirim_service_radius_km')->value('value') ?: 25);
        $distKm   = $this->haversineKm(
            self::BANDUNG_LAT, self::BANDUNG_LNG,
            (float) $prepared['delivery_latitude'], (float) $prepared['delivery_longitude'],
        );

        if ($distKm > $radiusKm) {
            throw ValidationException::withMessages([
                'delivery_address' => ["Delivery address is outside the Kirim service area ({$radiusKm} km from Bandung center)."],
            ]);
        }

        $prepared['depot_id'] = $depot->id;

        return $prepared;
    }

    private function createSistemOrder(User $user, array $d, array $lines, float $total, string $method, ?string $cashierName): DeliveryOrder
    {
        $merchantId = $user->merchant_id;

        $order = DeliveryOrder::create([
            'ulid'                     => (string) Str::ulid(),
            'order_number'             => $this->nextOrderNumber($merchantId, 'ORD', 'order_seq'),
            'merchant_id'              => $merchantId,
            'delivery_type'            => 'merchant_managed',
            'customer_id'              => $d['customer_id'],
            'customer_name'            => $d['customer_name'],
            'customer_phone'           => $d['customer_phone'],
            'product_name'             => $this->productSummary($lines),
            'items'                    => $this->orderItems($lines),
            'order_value'              => $total,
            'delivery_address'         => $d['delivery_address'],
            'delivery_latitude'        => $d['delivery_latitude'],
            'delivery_longitude'       => $d['delivery_longitude'],
            'delivery_notes'           => $d['delivery_notes'],
            'requested_delivery_date'  => $d['requested_delivery_date'] ?: today()->toDateString(),
            'requested_delivery_start' => $d['requested_delivery_start'] ?: now()->format('H:i'),
            'requested_delivery_end'   => $d['requested_delivery_end'],
            'cashier_name'             => $cashierName,
            'payment_method'           => in_array($method, self::ORDER_PAYMENT_ENUM, true) ? $method : null,
            'status'                   => 'pending',
            'order_created_at'         => now(),
            'created_by'               => $user->id,
        ]);
        OrderLines::write($order, array_map(fn ($l) => [
            'name' => $l['product']->name, 'unit' => $l['unit']->unit_label, 'quantity' => $l['qty'],
            'unit_price' => $l['unit_price'], 'line_total' => $l['subtotal'],
            'product_id' => $l['product']->id, 'product_unit_id' => $l['unit']->id,
        ], $lines), 'pos');

        // Same delivery-credit usage tracking as OrderController::store.
        $subscription = MerchantSubscription::where('merchant_id', $merchantId)
            ->whereIn('status', ['active', 'trial'])
            ->latest()
            ->first();
        if ($subscription && $subscription->plan?->delivery_limit !== null) {
            $subscription->increment('credits_used');
        }

        return $order;
    }

    private function createKirimOrder(User $user, array $d, array $lines, float $total, string $method): DeliveryOrder
    {
        $merchantId = $user->merchant_id;
        $batch      = $this->batchService->getOrOpenBatch();

        return DeliveryOrder::create([
            'ulid'                    => (string) Str::ulid(),
            'order_number'            => $this->nextOrderNumber($merchantId, 'KRM', 'kirim_order_seq'),
            'merchant_id'             => $merchantId,
            'delivery_type'           => 'hontal_kirim',
            'depot_id'                => $d['depot_id'],
            'batch_id'                => $batch->id,
            'customer_id'             => $d['customer_id'],
            'customer_name'           => $d['customer_name'],
            'customer_phone'          => $d['customer_phone'],
            'product_name'            => $this->productSummary($lines),
            'order_value'             => $total,
            'delivery_address'        => $d['delivery_address'],
            'delivery_latitude'       => $d['delivery_latitude'],
            'delivery_longitude'      => $d['delivery_longitude'],
            'delivery_notes'          => $d['delivery_notes'],
            'payment_method'          => in_array($method, self::ORDER_PAYMENT_ENUM, true) ? $method : null,
            'requested_delivery_date' => $d['requested_delivery_date'] ?: now()->toDateString(),
            'status'                  => 'pending',
            'order_created_at'        => now(),
            'created_by'              => $user->id,
        ]);
    }

    /** "Telur Omega (tray) x2, Minyak (pcs) x1" — what dispatch, klotter and the driver app display. */
    private function productSummary(array $lines): string
    {
        return collect($lines)
            ->map(fn ($l) => "{$l['product']->name} ({$l['unit']->unit_label}) x" . $this->formatQty($l['qty']))
            ->implode(', ');
    }

    /** Same {name, quantity} shape New Order stores in delivery_orders.items. */
    private function orderItems(array $lines): array
    {
        return array_map(fn ($l) => [
            'name'     => "{$l['product']->name} ({$l['unit']->unit_label})",
            'quantity' => $l['qty'],
        ], $lines);
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
    }

    /**
     * Uses the same cache key and DB-seeded fallback as OrderController / KirimOrderController,
     * so orders from POS and from New Order share one sequence and never collide.
     */
    private function nextOrderNumber(int $merchantId, string $prefix, string $cachePrefix): string
    {
        $today    = now()->format('Ymd');
        $cacheKey = "{$cachePrefix}:{$merchantId}:{$today}";

        if (!Cache::has($cacheKey)) {
            $max = DeliveryOrder::withoutGlobalScope(MerchantScope::class)
                ->where('merchant_id', $merchantId)
                ->where('order_number', 'like', "{$prefix}-{$today}-%")
                ->max('order_number');
            Cache::put($cacheKey, $max ? (int) substr($max, -4) : 0, now()->endOfDay());
        }

        return "{$prefix}-{$today}-" . str_pad(Cache::increment($cacheKey), 4, '0', STR_PAD_LEFT);
    }

    private function nextPosNumber(int $merchantId): string
    {
        $today    = now()->format('Ymd');
        $cacheKey = "pos_seq:{$merchantId}:{$today}";

        if (!Cache::has($cacheKey)) {
            $max = PosTransaction::withoutGlobalScope(MerchantScope::class)
                ->where('merchant_id', $merchantId)
                ->where('transaction_number', 'like', "POS-{$today}-%")
                ->max('transaction_number');
            Cache::put($cacheKey, $max ? (int) substr($max, -4) : 0, now()->endOfDay());
        }

        return "POS-{$today}-" . str_pad(Cache::increment($cacheKey), 4, '0', STR_PAD_LEFT);
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371;
        $dlat = deg2rad($lat2 - $lat1);
        $dlng = deg2rad($lng2 - $lng1);
        $a    = sin($dlat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
