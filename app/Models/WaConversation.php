<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class WaConversation extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'wa_id', 'customer_id', 'profile_name',
        'last_inbound_at', 'last_outbound_at', 'last_message_at', 'unread_count',
        'needs_attention', 'attention_reason', 'attention_at',
    ];

    protected $casts = [
        'last_inbound_at'  => 'datetime',
        'last_outbound_at' => 'datetime',
        'last_message_at'  => 'datetime',
        'unread_count'     => 'integer',
        'needs_attention'  => 'boolean',
        'attention_at'     => 'datetime',
    ];

    /** Free-form text is allowed within 24 hours of the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    public function messages()
    {
        return $this->hasMany(WaMessage::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
