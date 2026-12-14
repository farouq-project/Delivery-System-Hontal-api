<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A WhatsApp Business Account a client shared with Hontal's Meta app through Embedded Signup,
 * detected from the signup itself, the account_update webhook or Meta's list of shared accounts.
 * A Hontal admin attaches it to a merchant; that creates the merchant's wa_accounts row.
 *
 * Platform-level (no merchant scope): only Hontal admins list these. The business token is
 * encrypted at rest and never serialised.
 */
class WaOnboarding extends Model
{
    public const COEXISTENCE_SYNC_HOURS = 24;

    protected $fillable = [
        'waba_id', 'owner_business_id', 'waba_name', 'source', 'status', 'last_event', 'removed_reason',
        'phone_number_id', 'display_phone_number', 'verified_name', 'phone_numbers', 'is_on_biz_app', 'platform_type', 'number_status',
        'business_token', 'token_source', 'requested_by', 'requested_for_merchant_id', 'merchant_id', 'wa_account_id', 'attached_by',
        'onboarded_at', 'attached_at', 'contacts_sync_at', 'contacts_sync_request_id', 'history_sync_at', 'history_sync_request_id',
        'history_progress', 'history_declined', 'template_results', 'last_error', 'payload',
    ];

    protected $hidden = ['business_token'];

    protected $casts = [
        'business_token'   => 'encrypted',
        'phone_numbers'    => 'array',
        'is_on_biz_app'    => 'boolean',
        'history_declined' => 'boolean',
        'template_results' => 'array',
        'payload'          => 'array',
        'onboarded_at'     => 'datetime',
        'attached_at'      => 'datetime',
        'contacts_sync_at' => 'datetime',
        'history_sync_at'  => 'datetime',
    ];

    /** Meta allows the contacts and chat-history sync once, within 24 hours of onboarding */
    public function syncDeadline(): ?\Illuminate\Support\Carbon
    {
        return $this->onboarded_at?->copy()->addHours(self::COEXISTENCE_SYNC_HOURS);
    }

    public function canSync(): bool
    {
        $deadline = $this->syncDeadline();
        return $this->status === 'attached' && $this->is_on_biz_app === true && $this->wa_account_id
            && $deadline && $deadline->isFuture() && (!$this->contacts_sync_at || !$this->history_sync_at);
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function requestedFor()
    {
        return $this->belongsTo(Merchant::class, 'requested_for_merchant_id');
    }

    public function account()
    {
        return $this->belongsTo(WaAccount::class, 'wa_account_id');
    }
}
