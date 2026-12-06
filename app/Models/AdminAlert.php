<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * One admin alert on one channel for one recipient. In-app rows are the dashboard bell's inbox.
 * kind: question | failed_delivery | test; channel: in_app | push | email | whatsapp.
 */
class AdminAlert extends Model
{
    public const CHANNELS = ['in_app', 'push', 'email', 'whatsapp'];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'user_id', 'kind', 'channel', 'recipient', 'title', 'body', 'url', 'order_id',
        'source_message_id', 'wa_message_id', 'push_subscription_id', 'status', 'error', 'sent_at', 'read_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'read_at' => 'datetime',
    ];
}
