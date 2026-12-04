<?php

namespace App\Services\WhatsApp;

/**
 * Phone numbers as WhatsApp ids: digits with country code, no "+".
 * Indonesian local formats are converted: 0812… / 812… / +62 812… → 62812….
 */
final class PhoneNumber
{
    public static function toWaId(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62' . ltrim($digits, '0');
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        }

        $length = strlen($digits);
        return $length >= 10 && $length <= 15 ? $digits : null;
    }

    /** How people write the number: 6281200001234 → 0812-0000-1234; other countries keep +country code. */
    public static function display(string $waId): string
    {
        if (!str_starts_with($waId, '62')) {
            return '+' . $waId;
        }
        $local = '0' . substr($waId, 2);
        return implode('-', array_filter([substr($local, 0, 4), substr($local, 4, 4), substr($local, 8)], 'strlen'));
    }
}
