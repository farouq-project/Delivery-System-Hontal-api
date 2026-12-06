<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/** An admin user's device (browser or installed app) that receives push alerts. */
class PushSubscription extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'user_agent', 'last_success_at', 'last_error',
    ];

    protected $hidden = ['p256dh', 'auth'];

    protected $casts = [
        'last_success_at' => 'datetime',
    ];

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
