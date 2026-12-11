<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** A customer the team followed up on a day, ticked "OK" in the CRM's "Follow up today" list */
class CrmFollowUp extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = ['merchant_id', 'customer_id', 'follow_up_date', 'habit_status', 'done_at', 'done_by'];

    protected $casts = [
        'follow_up_date' => 'date:Y-m-d',
        'done_at'        => 'datetime',
    ];
}
