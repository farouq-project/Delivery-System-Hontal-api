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

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'enabled', 'notify_assigned', 'notify_arriving', 'notify_delivered', 'notify_failed',
        'eta_minutes', 'avg_speed_kmh', 'failure_messages', 'admin_wa_number',
    ];

    protected $casts = [
        'enabled'          => 'boolean',
        'notify_assigned'  => 'boolean',
        'notify_arriving'  => 'boolean',
        'notify_delivered' => 'boolean',
        'notify_failed'    => 'boolean',
        'eta_minutes'      => 'integer',
        'avg_speed_kmh'    => 'integer',
        'failure_messages' => 'array',
    ];

    /** The merchant's settings, or unsaved defaults (everything off). Works without a logged-in user. */
    public static function forMerchant(int $merchantId): self
    {
        return static::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->first()
            ?? new static([
                'merchant_id'   => $merchantId,
                'eta_minutes'   => config('whatsapp.default_eta_minutes', 5),
                'avg_speed_kmh' => config('whatsapp.default_speed_kmh', 20),
            ]);
    }

    public function allows(string $event): bool
    {
        return $this->enabled && in_array($event, self::EVENTS, true) && (bool) $this->{"notify_{$event}"};
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
