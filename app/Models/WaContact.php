<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A contact from the merchant's WhatsApp Business app address book (coexistence contacts sync) */
class WaContact extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = ['merchant_id', 'wa_account_id', 'wa_id', 'full_name', 'first_name', 'removed_at'];

    protected $casts = ['removed_at' => 'datetime'];
}
