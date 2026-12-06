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
    ];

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

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
