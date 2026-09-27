<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'name', 'sku', 'barcode', 'description', 'category',
        'base_unit', 'stock_qty', 'default_cost', 'low_stock_threshold', 'is_active',
    ];

    protected $casts = [
        'stock_qty'           => 'decimal:3',
        'default_cost'        => 'decimal:4',
        'low_stock_threshold' => 'decimal:3',
        'is_active'           => 'boolean',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function units()
    {
        return $this->hasMany(ProductUnit::class)->orderBy('sort_order')->orderBy('conversion_to_base');
    }

    public function activeUnits()
    {
        return $this->units()->where('is_active', true);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function isLowStock(): bool
    {
        return $this->low_stock_threshold !== null
            && (float) $this->stock_qty <= (float) $this->low_stock_threshold;
    }

    /** A product with ledger or sales history can only be archived, never hard-deleted. */
    public function hasHistory(): bool
    {
        return $this->movements()->exists()
            || PosTransactionItem::where('product_id', $this->id)->exists();
    }
}
