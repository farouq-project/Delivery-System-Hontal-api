<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A follow-up, promo or promo-consent message an admin opened from Hontal (see Outreach) */
class WaOutreachMessage extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $guarded = ['id'];

    protected $casts = ['opened_at' => 'datetime', 'confirmed_at' => 'datetime', 'decided_at' => 'datetime',
        'starts_on' => 'date', 'ends_on' => 'date', 'active' => 'boolean'];
}
