<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\MerchantPublicPage;
use App\Models\MerchantSetting;
use App\Models\Product;
use App\Models\WaAccount;
use Illuminate\Support\Str;

/**
 * The merchant's public business page: one template for every client, filled from what Hontal
 * already knows (name, contact, address, opening hours, products). It gives a business without
 * a website an address to give Meta when connecting WhatsApp. Only shown once the owner publishes
 * it, and only the details the owner leaves switched on. Never any customer data.
 */
class BusinessPage
{
    /** Paths of app.hontal.id and words that must not become a page name */
    public const RESERVED = ['admin', 'api', 'app', 'hontal', 'login', 'register', 'settings', 'track', 'toko', 'www', 'driver', 'invoice', 'kirim', 'help', 'support'];

    private const DAYS = ['mon' => 'Senin', 'tue' => 'Selasa', 'wed' => 'Rabu', 'thu' => 'Kamis', 'fri' => 'Jumat', 'sat' => 'Sabtu', 'sun' => 'Minggu'];

    /** The saved page, or an unsaved default (unpublished) with a free slug */
    public function forMerchant(Merchant $merchant): MerchantPublicPage
    {
        return MerchantPublicPage::where('merchant_id', $merchant->id)->first()
            ?? new MerchantPublicPage(['merchant_id' => $merchant->id, 'slug' => $this->freeSlug($merchant), 'enabled' => false,
                'show_address' => true, 'show_phone' => true, 'show_email' => true, 'show_hours' => true, 'show_products' => true]);
    }

    public static function url(string $slug): string
    {
        return rtrim((string) (config('whatsapp.dashboard_url') ?: 'https://app.hontal.id'), '/') . '/toko/' . $slug;
    }

    public static function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{1,58}[a-z0-9])$/', $slug) && !in_array($slug, self::RESERVED, true);
    }

    /** What the public page shows: only the switched-on details, nothing about customers */
    public function publicData(MerchantPublicPage $page): array
    {
        $merchant = Merchant::withoutGlobalScopes()->findOrFail($page->merchant_id);
        $settings = MerchantSetting::where('merchant_id', $merchant->id)->first();
        $whatsapp = WaAccount::activeFor($merchant->id)?->display_phone_number;
        $phone = $whatsapp ?: $merchant->phone;

        return [
            'name' => $merchant->company_name,
            'description' => $page->description ?: $this->defaultDescription($merchant, $settings),
            'logo_url' => $this->logo($merchant->logo_path),
            'brand_color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) $merchant->brand_color) ? $merchant->brand_color : null,
            'region' => $settings?->operating_region ?: null,
            'address' => $page->show_address ? ($merchant->address ?: null) : null,
            'phone' => $page->show_phone && $phone ? $this->displayPhone($phone) : null,
            'whatsapp' => $page->show_phone && $phone ? $this->waDigits($phone) : null,
            'email' => $page->show_email ? ($merchant->email ?: null) : null,
            'hours' => $page->show_hours ? $this->hours($settings) : null,
            'products' => $page->show_products
                ? Product::withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('is_active', true)->orderBy('name')->limit(24)->pluck('name')->all()
                : [],
            'updated_at' => $page->updated_at?->toIso8601String(),
        ];
    }

    private function freeSlug(Merchant $merchant): string
    {
        $base = Str::slug(Str::limit((string) $merchant->company_name, 50, '')) ?: 'toko';
        $base = self::validSlug($base) ? $base : 'toko-' . $merchant->id;
        $slug = $base;
        for ($i = 2; MerchantPublicPage::where('slug', $slug)->where('merchant_id', '<>', $merchant->id)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }
        return $slug;
    }

    private function defaultDescription(Merchant $merchant, ?MerchantSetting $settings): string
    {
        $what = trim((string) ($settings?->business_category ?: $settings?->business_type ?: ''));
        $where = trim((string) ($settings?->operating_region ?: ''));
        $text = $what !== '' ? Str::ucfirst(str_replace('_', ' ', $what)) : 'Penjualan dan pengantaran pesanan';
        return $text . ($where !== '' ? " di {$where}" : '') . '. Pesan dengan mudah lewat WhatsApp.';
    }

    /** "Senin–Sabtu, 07.00–17.00" */
    private function hours(?MerchantSetting $settings): ?string
    {
        if (!$settings || !$settings->working_hours_start || !$settings->working_hours_end) {
            return null;
        }
        $days = array_values(array_filter((array) $settings->working_days, fn ($d) => isset(self::DAYS[$d])));
        $order = array_keys(self::DAYS);
        usort($days, fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));
        $span = '';
        if ($days) {
            $idx = array_map(fn ($d) => array_search($d, $order, true), $days);
            $continuous = $idx === range($idx[0], $idx[0] + count($idx) - 1);
            $span = count($days) === 7 ? 'Setiap hari'
                : ($continuous && count($days) > 2 ? self::DAYS[$days[0]] . '–' . self::DAYS[end($days)] : implode(', ', array_map(fn ($d) => self::DAYS[$d], $days)));
        }
        $time = str_replace(':', '.', substr((string) $settings->working_hours_start, 0, 5)) . '–' . str_replace(':', '.', substr((string) $settings->working_hours_end, 0, 5));
        return trim(($span ? "{$span}, " : '') . $time);
    }

    private function logo(?string $path): ?string
    {
        return $path && preg_match('#^https://#i', $path) ? $path : null;
    }

    private function waDigits(string $phone): string
    {
        $d = preg_replace('/\D+/', '', $phone);
        return str_starts_with($d, '0') ? '62' . substr($d, 1) : $d;
    }

    /** +62 851-1131-8921 */
    private function displayPhone(string $phone): string
    {
        $d = $this->waDigits($phone);
        if (str_starts_with($d, '62') && strlen($d) >= 10) {
            $rest = substr($d, 2);
            return '+62 ' . implode('-', array_filter([substr($rest, 0, 3), substr($rest, 3, 4), substr($rest, 7)]));
        }
        return trim($phone);
    }
}
