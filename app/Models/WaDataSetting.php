<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per merchant: whether Hontal may use its chats to improve its own bot (default OFF), how long
 * chats are kept, the media storage limit, and the shadow-mode and knowledge-base switches (OFF).
 */
class WaDataSetting extends Model
{
    public const DEFAULTS = ['training_consent' => false, 'retention_months' => 12, 'media_limit_mb' => 1024, 'shadow_mode' => false, 'kb_live' => false];

    protected $fillable = [
        'merchant_id', 'training_consent', 'consent_changed_at', 'consent_changed_by', 'retention_months', 'media_limit_mb',
        'shadow_mode', 'kb_live', 'pruned_at',
    ];

    protected $casts = [
        'training_consent' => 'boolean', 'shadow_mode' => 'boolean', 'kb_live' => 'boolean',
        'retention_months' => 'integer', 'media_limit_mb' => 'integer',
        'consent_changed_at' => 'datetime', 'pruned_at' => 'datetime',
    ];

    /** The saved row, or the defaults (unsaved) */
    public static function for(int $merchantId): self
    {
        return static::where('merchant_id', $merchantId)->first() ?? new static(['merchant_id' => $merchantId] + self::DEFAULTS);
    }
}
