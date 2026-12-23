<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A merchant's follow-up & promo switch and texts (no row: off, Hontal's texts) */
class WaOutreachSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['enabled' => 'boolean'];

    public static function for(int $merchantId): self
    {
        return static::where('merchant_id', $merchantId)->first() ?? new static(['merchant_id' => $merchantId, 'enabled' => false]);
    }
}
