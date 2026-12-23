<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A customer message that came from a Click-to-WhatsApp ad (see AdReferrals) */
class WaAdReferral extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $guarded = ['id'];

    protected $casts = ['received_at' => 'datetime'];
}
