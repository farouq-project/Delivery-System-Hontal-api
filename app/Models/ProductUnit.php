<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class ProductUnit extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'product_id', 'unit_label', 'conversion_to_base',
        'selling_price', 'is_default', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'conversion_to_base' => 'decimal:3',
        'selling_price'      => 'decimal:2',
        'is_default'         => 'boolean',
        'is_active'          => 'boolean',
        'sort_order'         => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function isBaseUnit(): bool
    {
        return (float) $this->conversion_to_base === 1.0;
    }

    public function isReferenced(): bool
    {
        return StockMovement::where('product_unit_id', $this->id)->exists()
            || PosTransactionItem::where('product_unit_id', $this->id)->exists();
    }
}
