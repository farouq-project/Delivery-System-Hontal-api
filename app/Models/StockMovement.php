<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    // Append-only ledger, same convention as OrderStatusHistory / HontalKirimCreditTransaction.
    const UPDATED_AT = null;

    public const TYPE_IN         = 'in';
    public const TYPE_OUT        = 'out';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_SALE       = 'sale';

    public const TYPES = [self::TYPE_IN, self::TYPE_OUT, self::TYPE_ADJUSTMENT, self::TYPE_SALE];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'product_id', 'product_unit_id', 'type',
        'qty', 'unit_label', 'conversion_to_base', 'qty_base',
        'unit_cost', 'base_unit_cost', 'stock_before', 'stock_after',
        'reference_type', 'reference_id', 'notes', 'created_by',
    ];

    protected $casts = [
        'qty'                => 'decimal:3',
        'conversion_to_base' => 'decimal:3',
        'qty_base'           => 'decimal:3',
        'unit_cost'          => 'decimal:2',
        'base_unit_cost'     => 'decimal:4',
        'stock_before'       => 'decimal:3',
        'stock_after'        => 'decimal:3',
        'created_at'         => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function unit()
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
