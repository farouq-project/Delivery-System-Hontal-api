<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;

class WaTemplate extends Model
{
    /** Customer notifications, the admin's failure alert, and the admin alert for customer questions */
    public const EVENTS = ['assigned', 'arriving', 'delivered', 'failed', 'failed_admin', 'inquiry_admin'];

    /** Variables a customer template may use. failure_reason is the customer-friendly text, never the driver's own words. */
    public const VARIABLES = [
        'customer_name', 'order_number', 'merchant_name', 'driver_name', 'tracking_url', 'tracking_token',
        'eta_minutes', 'failure_reason', 'products', 'order_value',
    ];

    /** Extra variables only the admin alert (failed_admin) may use */
    public const ADMIN_VARIABLES = ['failure_detail', 'customer_phone', 'delivery_address'];

    /** Extra variables only the admin's question alert (inquiry_admin) may use */
    public const INQUIRY_VARIABLES = ['customer_contact', 'customer_question'];

    /** Hontal's standard templates: a sync from Meta maps them to their event and {{n}} values */
    public const PRESETS = [
        'hontal_pesanan_dikirim'    => ['assigned', ['customer_name', 'order_number', 'eta_minutes']],
        'hontal_segera_tiba'        => ['arriving', ['customer_name', 'eta_minutes']],
        'hontal_pesanan_diterima'   => ['delivered', ['order_number', 'merchant_name']],
        'hontal_pengiriman_kendala' => ['failed', ['order_number', 'failure_reason']],
        'hontal_kendala_admin'      => ['failed_admin', ['order_number', 'driver_name', 'failure_detail', 'customer_phone']],
        'hontal_pertanyaan_admin'   => ['inquiry_admin', ['customer_contact', 'customer_question']],
    ];

    /** Customer templates never see the driver's words, contact details or customers' questions. */
    public static function allowedVariables(?string $event): array
    {
        return match ($event) {
            'failed_admin'  => array_merge(self::VARIABLES, self::ADMIN_VARIABLES),
            'inquiry_admin' => array_merge(self::VARIABLES, self::ADMIN_VARIABLES, self::INQUIRY_VARIABLES),
            default         => self::VARIABLES,
        };
    }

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
