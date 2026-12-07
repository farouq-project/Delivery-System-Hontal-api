<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class WaMessage extends Model
{
    /** Status order: a later webhook never moves a message backwards (read → delivered). */
    public const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'wa_conversation_id', 'order_id', 'wa_intake_id', 'direction', 'event', 'type',
        'template_name', 'wa_id', 'body', 'payload', 'wamid', 'status', 'error_code', 'error_message',
        'attempts', 'dedupe_key', 'sent_at', 'delivered_at', 'read_at', 'failed_at',
        'attention_reason', 'resolved_at', 'resolved_by', 'alert_message_id',
    ];

    protected $hidden = ['payload'];

    protected $casts = [
        'payload'      => 'array',
        'attempts'     => 'integer',
        'sent_at'      => 'datetime',
        'delivered_at' => 'datetime',
        'read_at'      => 'datetime',
        'failed_at'    => 'datetime',
        'resolved_at'  => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(DeliveryOrder::class, 'order_id');
    }

    public function conversation()
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }
}
