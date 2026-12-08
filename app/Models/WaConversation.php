<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class WaConversation extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'wa_id', 'customer_id', 'profile_name',
        'last_inbound_at', 'last_outbound_at', 'last_message_at', 'unread_count',
        'needs_attention', 'attention_reason', 'attention_at', 'unanswered_since', 'unanswered_alerted_at', 'handled_at',
    ];

    protected $casts = [
        'last_inbound_at'  => 'datetime',
        'last_outbound_at' => 'datetime',
        'last_message_at'  => 'datetime',
        'unread_count'     => 'integer',
        'needs_attention'  => 'boolean',
        'attention_at'     => 'datetime',
        'unanswered_since' => 'datetime',
        'unanswered_alerted_at' => 'datetime',
        'handled_at'       => 'datetime',
    ];

    /** Free-form text is allowed within 24 hours of the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    /**
     * The customer was answered: closes their open questions and ends the unanswered stretch
     * (no unanswered-message alert follows). $by: auto_reply | admin | app_reply | reply.
     * Returns how many questions were open.
     */
    public function resolveQuestions(string $by): int
    {
        $resolved = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $this->id)
            ->whereNotNull('attention_reason')
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'resolved_by' => $by]);
        if ($resolved || $this->needs_attention || $this->unanswered_since || $this->unanswered_alerted_at) {
            $this->update(['needs_attention' => false, 'unanswered_since' => null, 'unanswered_alerted_at' => null]);
        }
        return $resolved;
    }

    /**
     * "Mark handled": the admin dealt with everything the customer wrote so far. Closes the open
     * questions, and the chat-order bot never reads anything from before this moment.
     */
    public function markHandled(): void
    {
        $this->resolveQuestions('admin');
        $this->update(['unread_count' => 0, 'handled_at' => now()]);
    }

    /** Waiting for a reply since (null when answered or marked handled) */
    public function waitingSince(?WaMessage $lastMessage): ?Carbon
    {
        $since = $this->unanswered_since ?? ($lastMessage?->direction === 'inbound' ? $this->last_inbound_at : null);
        return $since && $this->handled_at && $this->handled_at->gte($since) ? null : $since;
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
