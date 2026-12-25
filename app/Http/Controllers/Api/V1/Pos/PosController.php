<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\PosTransaction;
use App\Models\Product;
use App\Services\Pos\PosTransactionService;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function __construct(private readonly PosTransactionService $pos) {}

    /** Sellable catalog for the cashier: active products with active units. Exact code match first. */
    public function products(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:100']);
        $s = trim((string) $request->search);

        $products = Product::where('merchant_id', $request->user()->merchant_id)
            ->where('is_active', true)
            ->with(['activeUnits:id,product_id,unit_label,conversion_to_base,selling_price,is_default'])
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$s}%")
                ->orWhere('sku', 'like', "%{$s}%")
                ->orWhere('barcode', 'like', "%{$s}%")))
            ->when($s !== '', fn ($q) => $q->orderByRaw(
                'CASE WHEN barcode = ? OR sku = ? THEN 0 ELSE 1 END', [$s, $s]))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'sku', 'barcode', 'base_unit', 'stock_qty', 'is_active'])
            ->filter(fn ($p) => $p->activeUnits->isNotEmpty())
            ->values();

        return response()->json(['data' => $products]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type'                       => 'required|in:walk_in,delivery',
            'items'                      => 'required|array|min:1|max:100',
            'items.*.product_unit_id'    => 'required|integer',
            'items.*.qty'                => 'required|numeric|gt:0|max:100000',
            'discount'                   => 'nullable|numeric|min:0',
            'payment_method'             => 'required|string|max:50',
            'amount_paid'                => 'nullable|numeric|min:0|max:9999999999',
            'cashier_name'               => 'nullable|string|max:100',
            'notes'                      => 'nullable|string|max:1000',
            // Delivery only
            'delivery_type'              => 'nullable|in:merchant_managed,hontal_kirim',
            'delivery_fee'               => 'nullable|numeric|min:0',
            'customer_id'                => 'nullable|integer',
            'customer_name'              => 'nullable|string|max:255',
            'customer_phone'             => 'nullable|string|max:20',
            'delivery_address'           => 'nullable|string',
            'delivery_latitude'          => 'nullable|numeric|between:-90,90',
            'delivery_longitude'         => 'nullable|numeric|between:-180,180',
            'delivery_notes'             => 'nullable|string',
            'requested_delivery_date'    => 'nullable|date',
            'requested_delivery_start'   => 'nullable|date_format:H:i',
            'requested_delivery_end'     => 'nullable|date_format:H:i',
            'depot_id'                   => 'nullable|integer',
            'fulfilment'                 => 'nullable|in:delivery,pickup',
        ]);

        $result = $this->pos->create($request->user(), $data);

        return response()->json([
            'data'     => $result['transaction'],
            'warnings' => $result['warnings'],
        ], 201);
    }

    public function index(Request $request)
    {
        $request->validate([
            'type'      => 'nullable|in:walk_in,delivery',
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
            'search'    => 'nullable|string|max:100',
            'per_page'  => 'nullable|integer|min:1|max:100',
        ]);

        $query = PosTransaction::where('merchant_id', $request->user()->merchant_id)
            ->withCount('items')
            ->with('deliveryOrder:id,order_number,status')
            ->when($request->type, fn ($q, $t) => $q->where('type', $t))
            ->when($request->date_from, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->date_to, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('transaction_number', 'like', "%{$s}%")
                ->orWhere('customer_name', 'like', "%{$s}%")))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return response()->json($query->paginate($request->per_page ?? 25));
    }

    /** Transaction plus the merchant and invoice details a printed receipt needs. */
    public function show(PosTransaction $transaction)
    {
        $merchant = Merchant::find($transaction->merchant_id, ['id', 'company_name', 'address', 'phone', 'invoice_footer']);
        // Read-only lookup — MerchantPlatformService::getInvoice() creates a settings row, which a GET must not do.
        $settings = MerchantSetting::where('merchant_id', $transaction->merchant_id)
            ->first(['invoice_prefix', 'invoice_date_format']);

        return response()->json(['data' => [
            ...$transaction->load(['items', 'deliveryOrder:id,order_number,status,delivery_type'])->toArray(),
            'receipt' => [
                'merchant_name'       => $merchant?->company_name,
                'merchant_address'    => $merchant?->address,
                'merchant_phone'      => $merchant?->phone,
                'invoice_footer'      => $merchant?->invoice_footer,
                'invoice_prefix'      => $settings?->invoice_prefix ?? 'INV-',
                'invoice_date_format' => $settings?->invoice_date_format ?? 'DD/MM/YYYY',
            ],
        ]]);
    }
}
