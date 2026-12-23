<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A promo the shop's admins can send once per customer (see Outreach) */
class WaOutreachPromo extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $guarded = ['id'];

    protected $casts = ['opened_at' => 'datetime', 'confirmed_at' => 'datetime', 'decided_at' => 'datetime',
        'starts_on' => 'date', 'ends_on' => 'date', 'active' => 'boolean'];
}
