<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    private const SORTS = ['name', 'sku', 'stock_qty', 'default_price', 'is_active', 'updated_at'];

    public function index(Request $request)
    {
        $request->validate([
            'search'    => 'nullable|string|max:100',
            'status'    => 'nullable|in:active,inactive,all',
            'sort'      => ['nullable', Rule::in(self::SORTS)],
            'direction' => 'nullable|in:asc,desc',
            'per_page'  => 'nullable|integer|min:1|max:100',
        ]);

        $sort      = $request->sort ?? 'name';
        $direction = $request->direction ?? 'asc';
        $status    = $request->status ?? 'all';

        $query = Product::query()
            ->where('merchant_id', $request->user()->merchant_id)
            ->addSelect(['products.*', 'default_price' => ProductUnit::select('selling_price')
                ->whereColumn('product_units.product_id', 'products.id')
                ->where('is_default', true)
                ->limit(1)])
            ->with('units')
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($request->search, function ($q, $s) {
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")
                    ->orWhere('sku', 'like', "%{$s}%")
                    ->orWhere('barcode', 'like', "%{$s}%"));
            })
            ->orderBy($sort, $direction)
            ->orderBy('products.id');

        return response()->json($query->paginate($request->per_page ?? 25));
    }

    public function show(Product $product)
    {
        return response()->json(['data' => $product->load('units')]);
    }

    public function store(Request $request)
    {
        $merchantId = $request->user()->merchant_id;
        $data       = $this->validateProduct($request, $merchantId);

        $product = DB::transaction(function () use ($data, $merchantId) {
            $product = Product::create([
                ...$this->productFields($data),
                'merchant_id' => $merchantId,
                'base_unit'   => $this->baseUnitLabel($data['units']),
            ]);

            foreach ($this->normalizeUnits($data['units']) as $i => $unit) {
                ProductUnit::create([...$unit, 'merchant_id' => $merchantId, 'product_id' => $product->id, 'sort_order' => $i]);
            }

            return $product;
        });

        return response()->json(['data' => $product->load('units')], 201);
    }

    public function update(Request $request, Product $product)
    {
        $merchantId = $request->user()->merchant_id;
        $data       = $this->validateProduct($request, $merchantId, $product);

        DB::transaction(function () use ($data, $product, $merchantId) {
            $this->syncUnits($product, $this->normalizeUnits($data['units']), $merchantId);

            $product->update([
                ...$this->productFields($data),
                'base_unit' => $this->baseUnitLabel($data['units']),
            ]);
        });

        return response()->json(['data' => $product->fresh()->load('units')]);
    }

    /** Hard-deletes a product with no history; otherwise archives it so past sales stay intact. */
    public function destroy(Product $product)
    {
        if ($product->hasHistory()) {
            $product->update(['is_active' => false]);
            return response()->json(['data' => ['archived' => true, 'deleted' => false]]);
        }

        DB::transaction(function () use ($product) {
            ProductUnit::where('product_id', $product->id)->delete();
            $product->delete();
        });

        return response()->json(['data' => ['archived' => false, 'deleted' => true]]);
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:activate,deactivate,delete',
            'ids'    => 'required|array|min:1|max:500',
            'ids.*'  => 'integer',
        ]);

        $products = Product::where('merchant_id', $request->user()->merchant_id)
            ->whereIn('id', $data['ids'])
            ->get();

        $deleted = 0;
        $archived = 0;
        $updated = 0;

        DB::transaction(function () use ($products, $data, &$deleted, &$archived, &$updated) {
            foreach ($products as $product) {
                if ($data['action'] === 'delete') {
                    if ($product->hasHistory()) {
                        $product->update(['is_active' => false]);
                        $archived++;
                    } else {
                        ProductUnit::where('product_id', $product->id)->delete();
                        $product->delete();
                        $deleted++;
                    }
                } else {
                    $product->update(['is_active' => $data['action'] === 'activate']);
                    $updated++;
                }
            }
        });

        return response()->json(['data' => compact('deleted', 'archived', 'updated')]);
    }

    private function validateProduct(Request $request, int $merchantId, ?Product $product = null): array
    {
        $unique = fn (string $col) => Rule::unique('products', $col)
            ->where('merchant_id', $merchantId)
            ->ignore($product?->id);

        $data = $request->validate([
            'name'                       => 'required|string|max:255',
            'sku'                        => ['nullable', 'string', 'max:100', $unique('sku')],
            'barcode'                    => ['nullable', 'string', 'max:100', $unique('barcode')],
            'description'                => 'nullable|string|max:2000',
            'category'                   => 'nullable|string|max:100',
            'low_stock_threshold'        => 'nullable|numeric|min:0',
            'is_active'                  => 'boolean',
            'units'                      => 'required|array|min:1|max:20',
            'units.*.id'                 => 'nullable|integer',
            'units.*.unit_label'         => 'required|string|max:30|distinct:ignore_case',
            'units.*.conversion_to_base' => 'required|numeric|gt:0|max:1000000',
            'units.*.selling_price'      => 'required|numeric|min:0|max:9999999999',
            'units.*.is_default'         => 'boolean',
            'units.*.is_active'          => 'boolean',
        ]);

        $baseUnits = array_values(array_filter($data['units'], fn ($u) => (float) $u['conversion_to_base'] === 1.0));
        if (count($baseUnits) !== 1) {
            throw ValidationException::withMessages([
                'units' => ['Exactly one unit must be the base unit (conversion = 1). Stock is counted in that unit.'],
            ]);
        }

        // Once a product has stock history, the base unit's identity is fixed: switching base
        // would silently reinterpret the stored stock quantity in a different unit.
        if ($product && $product->hasHistory()) {
            $currentBase = $product->units()->where('conversion_to_base', 1)->first();
            if ($currentBase && (int) ($baseUnits[0]['id'] ?? 0) !== $currentBase->id) {
                throw ValidationException::withMessages([
                    'units' => ['The base unit cannot be changed after the product has stock history.'],
                ]);
            }
        }

        return $data;
    }

    private function productFields(array $data): array
    {
        return [
            'name'                => $data['name'],
            'sku'                 => ($data['sku'] ?? null) ?: null,
            'barcode'             => ($data['barcode'] ?? null) ?: null,
            'description'         => $data['description'] ?? null,
            'category'            => $data['category'] ?? null,
            'low_stock_threshold' => $data['low_stock_threshold'] ?? null,
            'is_active'           => $data['is_active'] ?? true,
        ];
    }

    private function baseUnitLabel(array $units): string
    {
        foreach ($units as $u) {
            if ((float) $u['conversion_to_base'] === 1.0) {
                return $u['unit_label'];
            }
        }
        return 'pcs';
    }

    /** Ensures exactly one default unit (falls back to the base unit). */
    private function normalizeUnits(array $units): array
    {
        $defaultSeen = false;
        $normalized  = [];

        foreach ($units as $u) {
            $isDefault = !empty($u['is_default']) && !$defaultSeen;
            $defaultSeen = $defaultSeen || $isDefault;
            $normalized[] = [
                'id'                 => $u['id'] ?? null,
                'unit_label'         => trim($u['unit_label']),
                'conversion_to_base' => (float) $u['conversion_to_base'],
                'selling_price'      => (float) $u['selling_price'],
                'is_default'         => $isDefault,
                'is_active'          => $u['is_active'] ?? true,
            ];
        }

        if (!$defaultSeen) {
            foreach ($normalized as &$u) {
                if ($u['conversion_to_base'] === 1.0) {
                    $u['is_default'] = true;
                    break;
                }
            }
            unset($u);
        }

        return array_map(function ($u) {
            if ($u['id'] === null) {
                unset($u['id']);
            }
            return $u;
        }, $normalized);
    }

    /**
     * Updates units by id, creates new ones, and for units removed from the list deletes
     * them if unused or deactivates them if they appear in stock or sales history.
     * Re-adding a label that matches an existing (possibly deactivated) unit revives it
     * rather than violating the unique(product_id, unit_label) constraint.
     */
    private function syncUnits(Product $product, array $units, int $merchantId): void
    {
        $existing = ProductUnit::where('product_id', $product->id)->get()->keyBy('id');
        $byLabel  = $existing->keyBy(fn ($u) => mb_strtolower($u->unit_label));
        $keepIds  = [];
        $pending  = [];

        foreach ($units as $i => $u) {
            $target = null;
            if (!empty($u['id'])) {
                $target = $existing->get((int) $u['id']);
                if (!$target) {
                    throw ValidationException::withMessages(["units.{$i}.id" => ['Unit does not belong to this product.']]);
                }
            } else {
                $target = $byLabel->get(mb_strtolower($u['unit_label']));
            }

            $fields = [
                'unit_label'         => $u['unit_label'],
                'conversion_to_base' => $u['conversion_to_base'],
                'selling_price'      => $u['selling_price'],
                'is_default'         => $u['is_default'],
                'is_active'          => $u['is_active'],
                'sort_order'         => $i,
            ];

            if ($target) {
                $keepIds[] = $target->id;
            }

            $pending[] = [$target, $fields];
        }

        // Removed units are cleared before writes so a deleted unit's label can be reused.

        foreach ($existing as $id => $unit) {
            if (in_array($id, $keepIds, true)) {
                continue;
            }
            if ($unit->isReferenced()) {
                $unit->update(['is_active' => false, 'is_default' => false]);
            } else {
                $unit->delete();
            }
        }

        foreach ($pending as [$target, $fields]) {
            if ($target) {
                $target->update($fields);
            } else {
                ProductUnit::create([...$fields, 'merchant_id' => $merchantId, 'product_id' => $product->id]);
            }
        }
    }
}
