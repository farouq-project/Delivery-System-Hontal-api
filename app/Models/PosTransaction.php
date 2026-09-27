<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class PosTransaction extends Model
{
    public const TYPE_WALK_IN  = 'walk_in';
    public const TYPE_DELIVERY = 'delivery';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'ulid', 'merchant_id', 'transaction_number', 'type', 'status', 'delivery_order_id',
        'customer_id', 'customer_name', 'customer_phone',
        'subtotal', 'discount', 'delivery_fee', 'total',
        'payment_method', 'amount_paid', 'change_amount',
        'cashier_name', 'notes', 'created_by', 'completed_at',
    ];

    protected $casts = [
        'subtotal'      => 'decimal:2',
        'discount'      => 'decimal:2',
        'delivery_fee'  => 'decimal:2',
        'total'         => 'decimal:2',
        'amount_paid'   => 'decimal:2',
        'change_amount' => 'decimal:2',
        'completed_at'  => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(PosTransactionItem::class);
    }

    public function deliveryOrder()
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
