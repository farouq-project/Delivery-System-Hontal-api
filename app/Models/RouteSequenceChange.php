<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A person's change to a driver's stop order: a drag on the live map, or "Optimise again" */
class RouteSequenceChange extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'route_id', 'route_assignment_id', 'user_id', 'kind', 'before_stop_ids', 'after_stop_ids', 'moved_stop_ids',
        'before_m', 'after_m', 'before_min', 'after_min', 'distance_source', 'undone_at', 'undone_by',
    ];

    protected $casts = [
        'before_stop_ids' => 'array',
        'after_stop_ids'  => 'array',
        'moved_stop_ids'  => 'array',
        'undone_at'       => 'datetime',
    ];
}
