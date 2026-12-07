<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class AiUsageLog extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_intake_id', 'provider', 'model', 'purpose',
        'input_tokens', 'cached_tokens', 'output_tokens', 'reasoning_tokens', 'cost_usd',
        'duration_ms', 'success', 'error',
    ];

    protected $casts = [
        'cost_usd' => 'float',
        'success'  => 'boolean',
    ];

    /** The merchant's AI spending since the start of this calendar month in its time zone (USD) */
    public static function spentThisMonth(int $merchantId, string $timezone): float
    {
        $start = Carbon::now($timezone)->startOfMonth()->setTimezone(config('app.timezone'));
        return (float) static::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)->where('created_at', '>=', $start)->sum('cost_usd');
    }
}
