<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\RouteGenerated;
use App\Http\Controllers\Controller;
use App\Http\Traits\ResolvesCurrentMerchant;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteSequenceChange;
use App\Models\RouteStop;
use App\Services\Billing\OrderFulfilment;
use App\Services\OrderService;
use App\Services\Orders\OrderDriverLog;
use App\Services\RoutingEngine\AssignmentOptimizer;
use App\Services\RoutingEngine\RouteChangedException;
use App\Services\RoutingEngine\RoutingEngineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RouteController extends Controller
{
    use ResolvesCurrentMerchant;

    public function __construct(
        private readonly RoutingEngineService $engine,
        private readonly OrderService         $orderService,
    ) {}

    public function index(Request $request)
    {
        $merchantId = $request->user()->merchant_id;

        $routes = Route::where('merchant_id', $merchantId)
            ->when($request->date,   fn($q, $d) => $q->where('route_date', $d))
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->withCount('assignments')
            ->orderByDesc('route_date')
            ->paginate($request->per_page ?? 25);

        return response()->json($routes);
    }

    public function generate(Request $request)
    {
        $request->validate([
            'route_date' => 'required|date',
        ]);

        $merchant = $request->user()->merchant;
        $merchant->load('vipConfigs');

        try {
            $route = $this->engine->generate($merchant, $request->route_date);

            $orderCount = RouteStop::where('route_id', $route->id)->count();
            event(new RouteGenerated($route, $merchant, $request->user(), $orderCount));

            return response()->json(['data' => $this->loadFullRoute($route)], 201);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Route generation failed: ' . $e->getMessage()], 500);
        }
    }

    public function show(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        return response()->json(['data' => $this->loadFullRoute($route)]);
    }

    private function loadFullRoute(Route $route): Route
    {
        $route->load(['assignments' => function ($q) {
            $q->with(['driver:id,driver_name,phone,status,current_lat,current_lng,last_seen',
                      'stops' => fn($q) => $q->with('order:id,order_number,customer_name,delivery_address,delivery_latitude,delivery_longitude,status,requested_delivery_start,requested_delivery_end,product_name,items')->orderBy('stop_sequence')]);
        }]);

        return $route;
    }

    public function lock(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        $route->update(['locked_at' => now(), 'locked_by' => $request->user()->id]);
        return response()->json(['data' => $route->fresh()]);
    }

    public function unlock(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        $route->update(['locked_at' => null, 'locked_by' => null]);
        return response()->json(['data' => $route->fresh()]);
    }

    public function reset(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        $orderIds = RouteStop::where('route_id', $route->id)->pluck('order_id');

        $open = DeliveryOrder::whereIn('id', $orderIds)->whereNotIn('status', ['delivered', 'failed', 'cancelled']);
        (clone $open)->get()->each(fn ($o) => OrderFulfilment::assertReleasable($o)); // new rule: not once a driver has left
        OrderDriverLog::releasedMany((clone $open)->get(['id', 'merchant_id', 'driver_id']), 'route');
        $open->update(['status' => 'pending', 'driver_id' => null, 'assigned_at' => null, 'route_sequence' => null]);

        $route->delete();

        return response()->json(null, 204);
    }

    public function resetUnassigned(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        $nullAssignment = RouteAssignment::where('route_id', $route->id)
            ->whereNull('driver_id')
            ->first();

        if ($nullAssignment) {
            $orderIds = RouteStop::where('route_assignment_id', $nullAssignment->id)->pluck('order_id');

            DeliveryOrder::whereIn('id', $orderIds)
                ->update(['route_sequence' => null]);

            RouteStop::where('route_assignment_id', $nullAssignment->id)->delete();
            $route->decrement('total_stops', $orderIds->count());
            $nullAssignment->delete();
        }

        if ($route->assignments()->count() === 0) {
            $route->delete();
        }

        return response()->json(null, 204);
    }

    public function destroy(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        if (!in_array($request->user()->role, ['merchant_owner', 'super_admin', 'developer'])) {
            return response()->json(['message' => 'Only the merchant owner can delete a dispatch.'], 403);
        }

        $route->delete();
        return response()->json(null, 204);
    }

    public function reoptimize(Request $request, Route $route)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        $request->validate([
            'new_order_ids'    => 'nullable|array',
            'new_order_ids.*'  => 'integer|exists:delivery_orders,id',
        ]);

        $merchant = $request->user()->merchant;
        $merchant->load('vipConfigs');

        $newOrderIds      = $request->new_order_ids ?? [];
        $existingOrderIds = RouteStop::where('route_id', $route->id)->pluck('order_id')->toArray();
        $autoNewOrders    = DeliveryOrder::where('merchant_id', $merchant->id)
            ->where('status', 'pending')
            ->where('fulfilment', DeliveryOrder::FULFILMENT_DELIVERY)
            ->whereNotNull('delivery_latitude')
            ->whereNotIn('id', $existingOrderIds)
            ->pluck('id')
            ->toArray();

        $allNewIds = array_unique(array_merge($newOrderIds, $autoNewOrders));

        if (empty($allNewIds)) {
            return response()->json(['message' => 'No new orders to insert.'], 422);
        }

        try {
            $route = $this->engine->reoptimize($route, $allNewIds);
            return response()->json(['data' => $route]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Reoptimization failed: ' . $e->getMessage()], 500);
        }
    }

    public function updateStop(Request $request, Route $route, RouteStop $stop)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        $request->validate([
            'new_sequence'         => 'nullable|integer|min:1',
            'route_assignment_id'  => 'nullable|integer|exists:route_assignments,id',
            'is_locked'            => 'nullable|boolean',
        ]);

        abort_if((int) $stop->route_id !== (int) $route->id, 404);

        if ($request->has('new_sequence')) {
            if (!$this->canReorder($request)) {
                return response()->json(['message' => 'Only the owner or an admin can change stop numbers.'], 403);
            }
            // Moving to another driver also changes the order's driver — that is assign-order's job.
            if ($request->filled('route_assignment_id') && (int) $request->route_assignment_id !== (int) $stop->route_assignment_id) {
                return response()->json(['message' => 'Use assign-order to move a stop to another driver.'], 422);
            }

            $ids = RouteStop::where('route_assignment_id', $stop->route_assignment_id)
                ->orderBy('stop_sequence')
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->reject(fn($id) => $id === (int) $stop->id)
                ->values()
                ->all();
            $position = min((int) $request->new_sequence, count($ids) + 1) - 1;
            array_splice($ids, $position, 0, [(int) $stop->id]);

            $assignment = RouteAssignment::findOrFail($stop->route_assignment_id);
            if ($error = $this->lockedStopError($assignment, $ids)) {
                return response()->json(['message' => $error], 422);
            }
            $this->applyStopOrder($assignment, $ids);
        }

        if ($request->has('is_locked')) {
            $stop->update(['is_locked' => $request->is_locked]);
        }

        return response()->json(['data' => $stop->fresh()]);
    }

    /**
     * Set the full stop order of one driver (drag-and-drop in the live map's driver area).
     * stop_ids must list every stop of the assignment exactly once, in the new order.
     */
    public function reorderStops(Request $request, Route $route, RouteAssignment $assignment)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        abort_if((int) $assignment->route_id !== (int) $route->id, 404);

        if (!$this->canReorder($request)) {
            return response()->json(['message' => 'Only the owner or an admin can change stop numbers.'], 403);
        }
        if (!$assignment->driver_id) {
            return response()->json(['message' => 'Stop numbers can only be changed after the orders are assigned to a driver.'], 422);
        }

        $data = $request->validate([
            'stop_ids'   => 'required|array|min:1',
            'stop_ids.*' => 'integer|distinct',
        ]);

        $ids     = array_map('intval', $data['stop_ids']);
        $current = RouteStop::where('route_assignment_id', $assignment->id)->pluck('id')->all();

        sort($current);
        $sorted = $ids;
        sort($sorted);
        if ($sorted !== $current) {
            return response()->json(['message' => 'The stop list has changed. Refresh and try again.'], 409);
        }

        if ($error = $this->lockedStopError($assignment, $ids)) {
            return response()->json(['message' => $error], 422);
        }

        $before = RouteStop::where('route_assignment_id', $assignment->id)->orderBy('stop_sequence')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->applyStopOrder($assignment, $ids);
        AssignmentOptimizer::recordManual($assignment, $before, $ids, $request->user()); // these stops keep their place when optimised again

        return response()->json(['data' => $this->loadFullRoute($route)]);
    }

    /**
     * "Optimise again" for one driver: the shortest order by road for the stops not done yet.
     * apply=false shows the distance before and after; apply=true writes it, and it can be undone.
     */
    public function optimiseAssignment(Request $request, Route $route, RouteAssignment $assignment, AssignmentOptimizer $optimizer)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        abort_if((int) $assignment->route_id !== (int) $route->id, 404);
        if (!$this->canReorder($request)) {
            return response()->json(['message' => 'Only the owner or an admin can change stop numbers.'], 403);
        }
        if (!$assignment->driver_id) {
            return response()->json(['message' => 'Only a driver’s stops can be optimised.'], 422);
        }
        $apply = $request->boolean('apply');
        try {
            $plan = $optimizer->plan($assignment);
            $change = $apply && $plan['moved'] > 0 ? $optimizer->apply($assignment, $plan, $request->user()) : null;
        } catch (RouteChangedException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => [
            'plan' => $plan, 'change' => $change?->only(['id', 'before_m', 'after_m', 'before_min', 'after_min', 'distance_source']),
            'route' => $apply ? $this->loadFullRoute($route) : null,
        ]]);
    }

    /** Puts a driver's stops back as they were before "Optimise again" (only when nothing changed since) */
    public function undoSequenceChange(Request $request, Route $route, int $change, AssignmentOptimizer $optimizer)
    {
        $this->authorizeMerchant($request, $route->merchant_id);
        if (!$this->canReorder($request)) {
            return response()->json(['message' => 'Only the owner or an admin can change stop numbers.'], 403);
        }
        $record = RouteSequenceChange::withoutGlobalScopes()->where('route_id', $route->id)->findOrFail($change);
        try {
            $optimizer->undo($record, $request->user());
        } catch (RouteChangedException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        return response()->json(['data' => $this->loadFullRoute($route)]);
    }

    /** Owner and admin (dispatcher) change stop numbers; platform roles may too. */
    private function canReorder(Request $request): bool
    {
        return in_array($request->user()->role, ['merchant_owner', 'dispatcher', 'super_admin', 'developer'], true);
    }

    /** A locked stop must keep its place in the list. */
    private function lockedStopError(RouteAssignment $assignment, array $newIds): ?string
    {
        $stops = RouteStop::where('route_assignment_id', $assignment->id)
            ->orderBy('stop_sequence')
            ->get(['id', 'stop_sequence', 'is_locked'])
            ->values();

        foreach ($stops as $index => $stop) {
            if ($stop->is_locked && ($newIds[$index] ?? null) !== (int) $stop->id) {
                return "Stop #{$stop->stop_sequence} is locked. Unlock it before changing the order around it.";
            }
        }
        return null;
    }

    /**
     * Renumber the stops 1..n in the given order and keep delivery_orders.route_sequence in step.
     * route_stops has UNIQUE (route_assignment_id, stop_sequence), so every stop is first moved
     * past the highest current number, then given its final number.
     */
    private function applyStopOrder(RouteAssignment $assignment, array $stopIds): void
    {
        DB::transaction(function () use ($assignment, $stopIds) {
            $stops = RouteStop::where('route_assignment_id', $assignment->id)
                ->lockForUpdate()
                ->get(['id', 'order_id', 'stop_sequence'])
                ->keyBy('id');

            $offset = (int) $stops->max('stop_sequence') + count($stopIds) + 1;
            RouteStop::where('route_assignment_id', $assignment->id)->increment('stop_sequence', $offset);

            foreach ($stopIds as $index => $id) {
                $stop  = $stops[$id];
                $seq   = $index + 1;
                $moved = (int) $stop->stop_sequence !== $seq;

                RouteStop::where('id', $id)->update(['stop_sequence' => $seq] + ($moved ? ['is_manually_placed' => true] : []));
                DeliveryOrder::withoutGlobalScopes()->where('id', $stop->order_id)->update(['route_sequence' => $seq]);
            }
        });
    }

    public function assignOrder(Request $request)
    {
        $merchantId = $request->user()->merchant_id;

        $request->validate([
            'order_id'  => 'required|integer|exists:delivery_orders,id',
            'driver_id' => 'required|integer|exists:drivers,id',
        ]);

        $order  = DeliveryOrder::where('merchant_id', $merchantId)->findOrFail($request->order_id);
        $driver = Driver::where('merchant_id', $merchantId)->findOrFail($request->driver_id);

        $route = $this->assignOrderToDriver($request, $order, $driver);

        return response()->json(['data' => $this->loadFullRoute($route)]);
    }

    public function assignOrders(Request $request)
    {
        $merchantId = $request->user()->merchant_id;

        $request->validate([
            'order_ids'   => 'required|array|min:1',
            'order_ids.*' => 'integer|exists:delivery_orders,id',
            'driver_id'   => 'required|integer|exists:drivers,id',
        ]);

        $driver = Driver::where('merchant_id', $merchantId)->findOrFail($request->driver_id);
        $orders = DeliveryOrder::where('merchant_id', $merchantId)->whereIn('id', $request->order_ids)->get();

        $orders = $orders->sortBy(fn($o) => $o->route_sequence ?? PHP_INT_MAX)->values();
        $orders->each(fn ($o) => OrderFulfilment::assertDeliverable($o)); // all or nothing: no store pickup

        $route = null;
        foreach ($orders as $order) {
            $route = $this->assignOrderToDriver($request, $order, $driver);
        }

        return response()->json(['data' => $this->loadFullRoute($route)]);
    }

    private function assignOrderToDriver(Request $request, DeliveryOrder $order, Driver $driver): Route
    {
        OrderFulfilment::assertDeliverable($order);
        if ($order->driver_id && (int) $order->driver_id !== (int) $driver->id) {
            OrderFulfilment::assertReleasable($order);
        }
        $routeDate = $order->requested_delivery_date ?? now()->format('Y-m-d');

        $route = Route::firstOrCreate(
            ['merchant_id' => $driver->merchant_id, 'route_date' => $routeDate],
            [
                'ulid'              => Str::ulid(),
                'status'            => 'draft',
                'generation_method' => 'manual',
                'generated_by'      => $request->user()->id,
                'generated_at'      => now(),
            ]
        );

        $assignment = RouteAssignment::firstOrCreate(
            ['route_id' => $route->id, 'driver_id' => $driver->id],
            ['sequence_number' => $route->assignments()->count() + 1]
        );

        // Carry over scores when moving an order from the unassigned group
        $existingStop = RouteStop::where('route_id', $route->id)->where('order_id', $order->id)->first();
        $scores = [];
        if ($existingStop) {
            $scores = [
                'distance_score' => $existingStop->distance_score,
                'waiting_score'  => $existingStop->waiting_score,
                'window_score'   => $existingStop->window_score,
                'vip_score'      => $existingStop->vip_score,
                'total_score'    => $existingStop->total_score,
            ];
            $oldAssignmentId = $existingStop->route_assignment_id;
            $oldSeq = $existingStop->stop_sequence;
            $existingStop->delete();
            RouteStop::where('route_assignment_id', $oldAssignmentId)
                ->where('stop_sequence', '>', $oldSeq)
                ->decrement('stop_sequence');
        }

        $nextSeq = (int) RouteStop::where('route_assignment_id', $assignment->id)->max('stop_sequence') + 1;

        RouteStop::create(array_merge([
            'route_id'            => $route->id,
            'route_assignment_id' => $assignment->id,
            'order_id'            => $order->id,
            'stop_sequence'       => $nextSeq,
            'is_manually_placed'  => true,
        ], $scores));

        if (!$existingStop) {
            $route->increment('total_stops');
        }

        $this->orderService->transition($order, 'assigned', $request->user(), [
            'driver_id' => $driver->id,
            'notes'     => "Assigned to driver #{$driver->id} via dispatch board",
        ]);

        return $route;
    }

    public function removeStop(Request $request, Route $route, RouteStop $stop)
    {
        $this->authorizeMerchant($request, $route->merchant_id);

        $asgmtId = $stop->route_assignment_id;
        $seq     = $stop->stop_sequence;

        if ($stopOrder = DeliveryOrder::find($stop->order_id)) {
            OrderFulfilment::assertReleasable($stopOrder); // new rule: not once the driver has left, nor a finished order
        }
        OrderDriverLog::releasedMany(DeliveryOrder::where('id', $stop->order_id)->get(['id', 'merchant_id', 'driver_id']), 'route');
        DeliveryOrder::where('id', $stop->order_id)
            ->update(['status' => 'pending', 'driver_id' => null, 'route_sequence' => null]);

        $stop->delete();

        RouteStop::where('route_assignment_id', $asgmtId)
            ->where('stop_sequence', '>', $seq)
            ->decrement('stop_sequence');

        $route->decrement('total_stops');

        return response()->json(null, 204);
    }
}
