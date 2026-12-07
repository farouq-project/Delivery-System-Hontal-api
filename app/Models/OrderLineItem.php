<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A product line of an order, with the price at order time when known (see OrderLines) */
class OrderLineItem extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'delivery_order_id', 'customer_id', 'product_id', 'product_unit_id',
        'name', 'unit', 'quantity', 'unit_price', 'line_total', 'source', 'position',
    ];

    protected $casts = [
        'quantity'   => 'float',
        'unit_price' => 'float',
        'line_total' => 'float',
        'position'   => 'integer',
    ];

    public function order()
    {
        return $this->belongsTo(DeliveryOrder::class, 'delivery_order_id');
    }
}
