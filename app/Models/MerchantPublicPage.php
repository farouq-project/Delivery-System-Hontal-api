<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A merchant's public business page (app.hontal.id/toko/{slug}); unpublished until the owner switches it on */
class MerchantPublicPage extends Model
{
    protected $fillable = [
        'merchant_id', 'slug', 'enabled', 'description',
        'show_address', 'show_phone', 'show_email', 'show_hours', 'show_products', 'published_at',
    ];

    protected $casts = [
        'enabled' => 'boolean', 'show_address' => 'boolean', 'show_phone' => 'boolean', 'show_email' => 'boolean',
        'show_hours' => 'boolean', 'show_products' => 'boolean', 'published_at' => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}
