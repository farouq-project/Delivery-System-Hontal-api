<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-merchant WhatsApp switches (default all off).
 */
class TenantWaSetting extends Model
{
    public const EVENTS = ['assigned', 'arriving', 'delivered', 'failed'];

    /** Customer questions the tracking auto-reply answers (matched without case, spaces or punctuation) */
    public const DEFAULT_KEYWORDS = ['sampai mana', 'kapan sampai', 'estimasi', 'jam berapa sampai', 'posisi', 'kurirnya dimana'];

    public const DEFAULT_REPLY = 'Oh baik kak, untuk pesanan kakak bisa dilihat di link tracking berikut ya kak 😊 {link}';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'enabled', 'notify_assigned', 'notify_arriving', 'notify_delivered', 'notify_failed',
        'eta_minutes', 'avg_speed_kmh', 'stop_minutes', 'eta_fallback_minutes', 'failure_messages', 'admin_wa_number',
        'auto_reply_enabled', 'auto_reply_keywords', 'auto_reply_text',
        'alert_in_app', 'alert_push', 'alert_email', 'alert_emails',
        'unanswered_alert_enabled', 'unanswered_minutes', 'quiet_hours_enabled', 'quiet_start', 'quiet_end',
        'intake_enabled', 'intake_keywords_enabled', 'intake_keywords', 'intake_ai_budget_usd',
        'intake_cod_enabled', 'intake_transfer_enabled', 'intake_bank_details',
        'payment_gateway_enabled', 'payment_gateway', 'payment_gateway_server_key', 'payment_gateway_client_key', 'payment_gateway_sandbox',
        'intake_greeting', 'intake_bot_reply', 'intake_cannot_answer', 'intake_change_reply', 'intake_followup_ai_cap',
        'intake_reply_delay_min', 'intake_reply_delay_max',
        'intake_remind_minutes', 'intake_expire_minutes', 'intake_order_form', 'intake_auto_start_minutes', 'intake_show_stock',
    ];

    /** The gateway's server key is a secret: encrypted at rest and never sent to the browser */
    protected $hidden = ['payment_gateway_server_key'];

    protected $casts = [
        'enabled'          => 'boolean',
        'notify_assigned'  => 'boolean',
        'notify_arriving'  => 'boolean',
        'notify_delivered' => 'boolean',
        'notify_failed'    => 'boolean',
        'eta_minutes'      => 'integer',
        'avg_speed_kmh'    => 'integer',
        'stop_minutes'     => 'integer',
        'eta_fallback_minutes' => 'integer',
        'failure_messages' => 'array',
        'auto_reply_enabled'  => 'boolean',
        'auto_reply_keywords' => 'array',
        'alert_in_app' => 'boolean',
        'alert_push'   => 'boolean',
        'alert_email'  => 'boolean',
        'alert_emails' => 'array',
        'unanswered_alert_enabled' => 'boolean',
        'unanswered_minutes'       => 'integer',
        'quiet_hours_enabled'      => 'boolean',
        'intake_enabled'           => 'boolean',
        'intake_keywords_enabled'  => 'boolean',
        'intake_keywords'          => 'array',
        'intake_ai_budget_usd'     => 'float',
        'intake_cod_enabled'       => 'boolean',
        'intake_transfer_enabled'  => 'boolean',
        'payment_gateway_enabled'  => 'boolean',
        'payment_gateway_server_key' => 'encrypted',
        'payment_gateway_sandbox'  => 'boolean',
        'intake_followup_ai_cap'   => 'integer',
        'intake_reply_delay_min'   => 'integer',
        'intake_reply_delay_max'   => 'integer',
        'intake_remind_minutes'    => 'integer',
        'intake_expire_minutes'    => 'integer',
        'intake_order_form'        => 'boolean',
        'intake_show_stock'        => 'boolean',
        'intake_auto_start_minutes' => 'integer',
    ];

    /** The merchant's settings, or unsaved defaults (everything off). Works without a logged-in user. */
    public static function forMerchant(int $merchantId): self
    {
        return static::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->first()
            ?? new static([
                'merchant_id'   => $merchantId,
                'eta_minutes'   => config('whatsapp.default_eta_minutes', 5),
                'avg_speed_kmh' => config('whatsapp.default_speed_kmh', 20),
                'stop_minutes'  => config('whatsapp.default_stop_minutes', 3),
                'eta_fallback_minutes' => config('whatsapp.default_eta_fallback_minutes', 60),
                'alert_in_app' => true,
                'alert_push'   => true,
                'alert_email'  => false,
                'unanswered_alert_enabled' => true,
                'unanswered_minutes'       => 10,
                'quiet_hours_enabled'      => false,
                'intake_enabled'           => false,
                'intake_keywords_enabled'  => false,
                'intake_ai_budget_usd'     => config('intake.default_budget_usd', 2.0),
                'intake_cod_enabled'       => true,
                'intake_transfer_enabled'  => false,
                'payment_gateway_enabled'  => false,
                'payment_gateway_sandbox'  => true,
                'intake_followup_ai_cap'   => 10,
                'intake_reply_delay_min'   => 90,
                'intake_reply_delay_max'   => 150,
                'intake_remind_minutes'    => 60,
                'intake_expire_minutes'    => 360,
            ]);
    }

    public function allows(string $event): bool
    {
        return $this->enabled && in_array($event, self::EVENTS, true) && (bool) $this->{"notify_{$event}"};
    }

    /** The tracking auto-reply also needs the master switch: off means nothing is sent at all. */
    public function autoReplies(): bool
    {
        return $this->enabled && $this->auto_reply_enabled;
    }

    public function keywords(): array
    {
        return $this->auto_reply_keywords ?: self::DEFAULT_KEYWORDS;
    }

    public function replyText(): string
    {
        return $this->auto_reply_text ?: self::DEFAULT_REPLY;
    }

    /** Order via chat also needs the master switch */
    public function intakes(): bool
    {
        return $this->enabled && $this->intake_enabled;
    }

    /** Customer words that may start an intake (only with the keyword switch on) */
    public function intakeKeywords(): array
    {
        return $this->intake_keywords ?: config('intake.default_keywords', []);
    }

    /** Payment methods the bot offers, in this order: cod | transfer | gateway (cash on delivery when none is usable) */
    public function intakePaymentMethods(): array
    {
        return array_values(array_filter([
            $this->intake_cod_enabled ? 'cod' : null,
            $this->intake_transfer_enabled && trim((string) $this->intake_bank_details) !== '' ? 'transfer' : null,
            $this->payment_gateway_enabled && $this->payment_gateway && $this->payment_gateway_server_key ? 'gateway' : null,
        ])) ?: ['cod'];
    }

    /** Seconds the bot waits before replying, picked at random between the merchant's min and max */
    public function replyDelay(): int
    {
        $min = max(0, (int) ($this->intake_reply_delay_min ?? 90));
        $max = max($min, (int) ($this->intake_reply_delay_max ?? 150));
        return random_int($min, $max);
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
