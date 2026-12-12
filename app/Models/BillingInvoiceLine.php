<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One order of an invoice's period as it stood at issue: included in the commission, or excluded and why */
class BillingInvoiceLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['invoice_id', 'order_id', 'order_number', 'delivery_date', 'customer_id', 'order_status', 'amount', 'included', 'reason'];

    protected $casts = ['delivery_date' => 'date:Y-m-d', 'amount' => 'decimal:2', 'included' => 'boolean'];
}
