<?php

namespace App\Services\WhatsApp;

/**
 * Customer-friendly wording for a failed delivery. The driver's own text (e.g. "Customer
 * refused", or anything typed on the dashboard) is never sent to the customer: it is matched
 * to one of these reasons, and the merchant's wording (or the default) is used instead.
 * Unrecognised text falls back to "other".
 */
final class FailureReasons
{
    /** Default customer texts; they complete "…mengalami kendala: {text}." */
    public const DEFAULTS = [
        'customer_unavailable' => 'kurir kami belum dapat bertemu penerima di lokasi',
        'address_not_found'    => 'kurir kami belum menemukan alamat pengiriman',
        'refused'              => 'pesanan belum dapat diserahkan kepada penerima',
        'item_damaged'         => 'ada kendala pada kondisi barang',
        'other'                => 'ada kendala dalam pengiriman',
    ];

    /** For the settings screen */
    public const LABELS = [
        'customer_unavailable' => 'Customer not at the address',
        'address_not_found'    => 'Address not found',
        'refused'              => 'Customer refused',
        'item_damaged'         => 'Item damaged',
        'other'                => 'Any other reason',
    ];

    /** Matched in order, case-insensitive; covers the driver apps' English and Indonesian choices */
    private const KEYWORDS = [
        'customer_unavailable' => ['not home', 'not at home', 'unavailable', 'not available', 'tidak ada di rumah', 'tidak di rumah',
                                   'tidak ada di tempat', 'tidak di tempat', 'tidak ada orang', 'tidak bisa dihubungi', 'tidak dapat dihubungi'],
        'address_not_found'    => ['address', 'alamat', 'lokasi tidak'],
        'refused'              => ['refus', 'reject', 'menolak', 'ditolak', 'tolak'],
        'item_damaged'         => ['damag', 'broken', 'rusak', 'pecah', 'bocor'],
    ];

    public static function classify(?string $raw): string
    {
        $text = mb_strtolower((string) $raw);
        foreach (self::KEYWORDS as $code => $words) {
            foreach ($words as $word) {
                if ($text !== '' && str_contains($text, $word)) {
                    return $code;
                }
            }
        }
        return 'other';
    }

    /** The text the customer sees: merchant wording for the reason, else the default; then the generic text. */
    public static function customerText(?string $raw, ?array $overrides = null): string
    {
        $code = self::classify($raw);
        $overrides = array_filter($overrides ?? [], fn ($v) => is_string($v) && trim($v) !== '');
        return trim($overrides[$code] ?? self::DEFAULTS[$code] ?? $overrides['other'] ?? self::DEFAULTS['other']);
    }
}
