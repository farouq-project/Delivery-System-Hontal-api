<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A merchant's WhatsApp Business number (Cloud API).
 * The access token and app secret are encrypted at rest and never serialised.
 */
class WaAccount extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
        static::creating(function (self $account) {
            $account->webhook_verify_token ??= Str::random(40);
        });
    }

    protected $fillable = [
        'merchant_id', 'connection_type', 'phone_number_id', 'waba_id', 'display_phone_number', 'verified_name',
        'access_token', 'token_expires_at', 'app_secret', 'webhook_verify_token', 'status', 'last_error',
        'connected_at', 'last_webhook_at',
    ];

    protected $hidden = ['access_token', 'app_secret'];

    protected $casts = [
        'access_token'     => 'encrypted',
        'app_secret'       => 'encrypted',
        'token_expires_at' => 'datetime',
        'connected_at'     => 'datetime',
        'last_webhook_at'  => 'datetime',
    ];

    /** The merchant's connected number, if any. Works without a logged-in user. */
    public static function activeFor(int $merchantId): ?self
    {
        return static::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->latest('id')
            ->first();
    }

    /** Secret used to check webhook signatures: the account's own, else the platform app's. */
    public function signingSecret(): ?string
    {
        return $this->app_secret ?: (config('whatsapp.app_secret') ?: null);
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
