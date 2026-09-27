<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\Pos\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockController extends Controller
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function stockIn(Request $request)
    {
        $data = $request->validate([
            'product_id'      => 'required|integer',
            'product_unit_id' => 'required|integer',
            'qty'             => 'required|numeric|gt:0|max:10000000',
            'unit_cost'       => 'nullable|numeric|min:0|max:9999999999',
            'notes'           => 'nullable|string|max:1000',
        ]);

        $movement = $this->inventory->stockIn(
            $request->user()->merchant_id, $data['product_id'], $data['product_unit_id'],
            (float) $data['qty'], isset($data['unit_cost']) ? (float) $data['unit_cost'] : null,
            $data['notes'] ?? null, $request->user()->id,
        );

        return response()->json(['data' => $movement->load('product:id,name,stock_qty,base_unit')], 201);
    }

    public function stockOut(Request $request)
    {
        $data = $request->validate([
            'product_id'      => 'required|integer',
            'product_unit_id' => 'required|integer',
            'qty'             => 'required|numeric|gt:0|max:10000000',
            'notes'           => 'required|string|max:1000',
        ]);

        $movement = $this->inventory->stockOut(
            $request->user()->merchant_id, $data['product_id'], $data['product_unit_id'],
            (float) $data['qty'], $data['notes'], $request->user()->id,
        );

        return response()->json(['data' => $movement->load('product:id,name,stock_qty,base_unit')], 201);
    }

    public function adjust(Request $request)
    {
        $data = $request->validate([
            'product_id'      => 'required|integer',
            'product_unit_id' => 'required|integer',
            'counted_qty'     => 'required|numeric|min:0|max:10000000',
            'notes'           => 'required|string|max:1000',
        ]);

        $movement = $this->inventory->adjust(
            $request->user()->merchant_id, $data['product_id'], $data['product_unit_id'],
            (float) $data['counted_qty'], $data['notes'], $request->user()->id,
        );

        return response()->json(['data' => $movement->load('product:id,name,stock_qty,base_unit')], 201);
    }

    public function movements(Request $request)
    {
        $request->validate([
            'product_id' => 'nullable|integer',
            'type'       => ['nullable', Rule::in(StockMovement::TYPES)],
            'date_from'  => 'nullable|date',
            'date_to'    => 'nullable|date',
            'search'     => 'nullable|string|max:100',
            'sort'       => 'nullable|in:created_at,qty_base,type',
            'direction'  => 'nullable|in:asc,desc',
            'per_page'   => 'nullable|integer|min:1|max:100',
        ]);

        $query = StockMovement::query()
            ->where('stock_movements.merchant_id', $request->user()->merchant_id)
            ->with(['product:id,name,sku,base_unit', 'creator:id,name'])
            ->when($request->product_id, fn ($q, $id) => $q->where('product_id', $id))
            ->when($request->type, fn ($q, $t) => $q->where('type', $t))
            ->when($request->date_from, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->date_to, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->when($request->search, fn ($q, $s) => $q->whereHas('product', fn ($p) => $p
                ->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->orderBy($request->sort ?? 'created_at', $request->direction ?? 'desc')
            ->orderByDesc('id');

        return response()->json($query->paginate($request->per_page ?? 25));
    }

    public function summary(Request $request)
    {
        $merchantId = $request->user()->merchant_id;
        $products   = Product::where('merchant_id', $merchantId)->where('is_active', true);

        return response()->json(['data' => [
            'active_products' => (clone $products)->count(),
            'out_of_stock'    => (clone $products)->where('stock_qty', '<=', 0)->count(),
            'low_stock'       => (clone $products)->whereNotNull('low_stock_threshold')
                ->where('stock_qty', '>', 0)
                ->whereColumn('stock_qty', '<=', 'low_stock_threshold')
                ->count(),
            // Value of stock on hand at last-known cost; products with no cost recorded are excluded.
            'stock_value'     => round((float) (clone $products)->whereNotNull('default_cost')
                ->where('stock_qty', '>', 0)
                ->selectRaw('COALESCE(SUM(stock_qty * default_cost), 0) as v')
                ->value('v'), 2),
            'movements_today' => StockMovement::where('merchant_id', $merchantId)
                ->whereDate('created_at', today())->count(),
        ]]);
    }
}
