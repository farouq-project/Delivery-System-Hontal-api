<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class WaTemplate extends Model
{
    /** Customer notifications plus the admin's failure alert */
    public const EVENTS = ['assigned', 'arriving', 'delivered', 'failed', 'failed_admin'];

    /** Variables a customer template may use. failure_reason is the customer-friendly text, never the driver's own words. */
    public const VARIABLES = [
        'customer_name', 'order_number', 'merchant_name', 'driver_name', 'tracking_url', 'tracking_token',
        'eta_minutes', 'failure_reason', 'products', 'order_value',
    ];

    /** Extra variables only the admin alert (failed_admin) may use */
    public const ADMIN_VARIABLES = ['failure_detail', 'customer_phone', 'delivery_address'];

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'wa_account_id', 'name', 'language', 'category', 'event', 'body_text', 'parameters',
        'button_url_parameter', 'meta_template_id', 'meta_status', 'is_active',
    ];

    protected $casts = [
        'parameters' => 'array',
        'is_active'  => 'boolean',
    ];

    /** The active template for a notification. Works without a logged-in user. */
    public static function forEvent(int $merchantId, string $event): ?self
    {
        return static::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->where('event', $event)
            ->where('is_active', true)
            ->latest('id')
            ->first();
    }
}
