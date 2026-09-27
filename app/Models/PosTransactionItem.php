<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class PosTransactionItem extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'pos_transaction_id', 'merchant_id', 'product_id', 'product_unit_id',
        'name_snapshot', 'sku_snapshot', 'unit_label_snapshot', 'conversion_snapshot',
        'qty', 'qty_base', 'unit_price', 'unit_cost', 'subtotal',
    ];

    protected $casts = [
        'conversion_snapshot' => 'decimal:3',
        'qty'                 => 'decimal:3',
        'qty_base'            => 'decimal:3',
        'unit_price'          => 'decimal:2',
        'unit_cost'           => 'decimal:2',
        'subtotal'            => 'decimal:2',
    ];

    public function transaction()
    {
        return $this->belongsTo(PosTransaction::class, 'pos_transaction_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
