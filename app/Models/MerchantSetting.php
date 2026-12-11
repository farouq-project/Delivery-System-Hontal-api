<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MerchantSetting extends Model
{
    use HasFactory;
    protected $fillable = [
        'merchant_id', 'depot_address', 'depot_latitude', 'depot_longitude',
        'routing_algorithm', 'auto_geocode_enabled', 'max_stops_per_driver', 'klotter_size', 'fuel_km_per_litre', 'fuel_price_per_litre',
        'order_edit_pin', 'hide_driver_logout', 'location_validation_radius', 'location_change_warning_radius',
        'working_hours_start', 'working_hours_end', 'gps_ping_interval_sec', 'gps_history_days',
        // Phase 3 — Merchant Platform
        'working_days', 'holiday_mode_enabled', 'max_delivery_radius_km', 'auto_dispatch',
        'tracking_expiry_hours', 'public_tracking_enabled', 'show_estimated_arrival', 'driver_location_visible',
        'whatsapp_notifications_enabled', 'email_notifications_enabled', 'push_notifications_enabled',
        'invoice_prefix', 'invoice_date_format',
        // Phase 6 — Routing Engine V2
        'routing_mode', 'distance_matrix_cache_ttl', 'batch_enforcement', 'two_opt_enabled',
        // Phase 6.2 — Business Profile
        'business_type', 'business_unit', 'business_category', 'operating_region', 'currency',
    ];

    protected $casts = [
        'auto_geocode_enabled'             => 'boolean',
        'hide_driver_logout'               => 'boolean',
        'depot_latitude'                   => 'float',
        'depot_longitude'                  => 'float',
        'max_stops_per_driver'             => 'integer',
        'klotter_size'                     => 'integer',
        'fuel_km_per_litre'                => 'float',
        'fuel_price_per_litre'             => 'integer',
        'location_validation_radius'        => 'integer',
        'location_change_warning_radius'    => 'integer',
        'gps_ping_interval_sec'            => 'integer',
        'gps_history_days'                 => 'integer',
        // Phase 3
        'working_days'                     => 'array',
        'holiday_mode_enabled'             => 'boolean',
        'max_delivery_radius_km'           => 'integer',
        'auto_dispatch'                    => 'boolean',
        'tracking_expiry_hours'            => 'integer',
        'public_tracking_enabled'          => 'boolean',
        'show_estimated_arrival'           => 'boolean',
        'driver_location_visible'          => 'boolean',
        'whatsapp_notifications_enabled'   => 'boolean',
        'email_notifications_enabled'      => 'boolean',
        'push_notifications_enabled'       => 'boolean',
        // Phase 6
        'distance_matrix_cache_ttl'        => 'integer',
        'batch_enforcement'                => 'boolean',
        'two_opt_enabled'                  => 'boolean',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
