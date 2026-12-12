<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An order being collected by the bot in a customer's WhatsApp chat (see IntakeEngine).
 */
class WaIntake extends Model
{
    /** The bot is still working on these (handed_over and the closed ones are not) */
    public const OPEN = ['collecting', 'awaiting_admin', 'awaiting_confirmation', 'awaiting_payment', 'payment_review'];

    /** The bot waits for the customer in these, so silence reminds and then expires */
    public const WAITING_FOR_CUSTOMER = ['collecting', 'awaiting_confirmation', 'awaiting_payment'];

    public const CLOSED = ['completed', 'cancelled', 'expired'];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'ulid', 'merchant_id', 'wa_account_id', 'wa_conversation_id', 'customer_id', 'order_id', 'wa_id',
        'status', 'started_by', 'started_by_user_id', 'handover_reason', 'admin_reason',
        'customer_name', 'salutation', 'items', 'notes',
        'address', 'address_detail', 'latitude', 'longitude', 'location_source', 'location_confirmed_at', 'distance_km', 'out_of_area', 'area_approved_at',
        'delivery_date', 'delivery_date_requested', 'payment_method', 'total',
        'payment_proof_path', 'payment_proof_message_id', 'payment_reference', 'payment_url', 'paid_at', 'paid_by',
        'pending_question', 'retries', 'last_processed_message_id', 'last_customer_message_at', 'waiting_since', 'reply_due_at', 'reply_nudge', 'reminded_at',
        'ai_calls', 'ai_input_tokens', 'ai_cached_tokens', 'ai_output_tokens', 'ai_cost_usd',
        'completed_at', 'closed_at',
        'followup_paused_at', 'followup_pause_reason', 'followup_quiet_until', 'followup_handovers', 'followup_ai_calls',
    ];

    protected $hidden = ['payment_proof_path'];

    protected $casts = [
        'items'                    => 'array',
        'retries'                  => 'array',
        'latitude'                 => 'float',
        'longitude'                => 'float',
        'distance_km'              => 'float',
        'out_of_area'              => 'boolean',
        'delivery_date_requested'  => 'boolean',
        'total'                    => 'float',
        'ai_cost_usd'              => 'float',
        'location_confirmed_at'    => 'datetime',
        'area_approved_at'         => 'datetime',
        'delivery_date'            => 'date:Y-m-d',
        'paid_at'                  => 'datetime',
        'last_customer_message_at' => 'datetime',
        'waiting_since'            => 'datetime',
        'reply_due_at'             => 'datetime',
        'reply_nudge'              => 'boolean',
        'reminded_at'              => 'datetime',
        'completed_at'             => 'datetime',
        'closed_at'                => 'datetime',
        'followup_paused_at'       => 'datetime',
        'followup_quiet_until'     => 'datetime',
        'followup_handovers'       => 'integer',
        'followup_ai_calls'        => 'integer',
    ];

    /** After-order mode: the order is not finished yet (or delivered within the last hours: status questions only) */
    public const FOLLOWUP_ORDER_STATUSES = ['pending', 'assigned', 'in_progress'];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The chat's intake the bot is working on, if any */
    public static function openFor(int $conversationId): ?self
    {
        return static::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversationId)
            ->whereIn('status', self::OPEN)->latest('id')->first();
    }

    /** The chat's latest intake that is not closed (open, or handed to the admin) */
    public static function activeFor(int $conversationId): ?self
    {
        return static::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversationId)
            ->whereNotIn('status', self::CLOSED)->latest('id')->first();
    }

    /** The bot is not answering this chat after the order (paused, or quiet while the admin replies) */
    public function followupPaused(): bool
    {
        return $this->followup_paused_at !== null || $this->quiet();
    }

    /**
     * The admin replied from the WhatsApp Business app a moment ago: the bot keeps quiet in the chat
     * until followup_quiet_until (used both while taking an order and after it)
     */
    public function quiet(): bool
    {
        return $this->followup_quiet_until !== null && $this->followup_quiet_until->isFuture();
    }

    public function conversation()
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function order()
    {
        return $this->belongsTo(DeliveryOrder::class, 'order_id');
    }
}
