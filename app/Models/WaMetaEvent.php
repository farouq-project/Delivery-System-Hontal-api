<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A notice from Meta about a WhatsApp account (or a change a status check found): policy
 * violation, restriction, disabled/reinstated, connection ended/restored, review and display-name
 * decisions, quality changes. level: critical | warning | info | ok.
 */
class WaMetaEvent extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'resolved_at' => 'datetime',
    ];
}
