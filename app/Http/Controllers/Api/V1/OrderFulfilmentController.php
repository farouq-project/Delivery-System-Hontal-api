<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ResolvesCurrentMerchant;
use App\Models\DeliveryOrder;
use App\Services\Billing\OrderFulfilment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An order's fulfilment (delivered or picked up at the store): its history, whether it is locked, and changing it */
class OrderFulfilmentController extends Controller
{
    use ResolvesCurrentMerchant;

    /** Who may change it: the owner and the admins; the cashier chooses it in POS */
    private const CHANGE_ROLES = ['merchant_owner', 'dispatcher', 'merchant_ops', 'super_admin', 'developer'];

    public function __construct(private readonly OrderFulfilment $fulfilment) {}

    public function show(Request $request, DeliveryOrder $order): JsonResponse
    {
        $this->authorizeMerchant($request, $order->merchant_id);

        return response()->json(['data' => $this->payload($order)]);
    }

    public function update(Request $request, DeliveryOrder $order): JsonResponse
    {
        $this->authorizeMerchant($request, $order->merchant_id);
        if (!in_array($request->user()->role, self::CHANGE_ROLES, true)) {
            abort(403, 'Only the owner or an admin can change this.');
        }
        $data = $request->validate(['fulfilment' => 'required|in:' . implode(',', OrderFulfilment::VALUES)]);

        return response()->json(['data' => $this->payload($this->fulfilment->change($order, $data['fulfilment'], $request->user()))]);
    }

    private function payload(DeliveryOrder $order): array
    {
        return [
            'order_id'   => $order->id,
            'fulfilment' => $order->fulfilment ?? DeliveryOrder::FULFILMENT_DELIVERY,
            'has_driver' => $order->driver_id !== null,
            'locked_by_invoice' => OrderFulfilment::lockingInvoice($order->id),
            'history'    => OrderFulfilment::history($order->id),
        ];
    }
}
