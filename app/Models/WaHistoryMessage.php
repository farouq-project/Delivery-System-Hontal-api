<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A message from before the number was connected (coexistence chat-history sync, up to 180 days).
 * Kept apart from wa_messages: the bot, alerts and auto-replies never see these.
 */
class WaHistoryMessage extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = ['merchant_id', 'wa_account_id', 'wa_id', 'wamid', 'direction', 'type', 'body', 'status', 'sent_at', 'phase',
        'payload', 'media_path', 'media_mime', 'media_size', 'media_status'];

    protected $hidden = ['payload'];

    protected $casts = ['sent_at' => 'datetime', 'payload' => 'array'];
}
