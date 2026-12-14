<?php

namespace App\Services\WhatsApp;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Hontal's own Meta app (Tech Provider): what Embedded Signup and the onboarding of client
 * accounts need. Stored in platform_settings — the app secret and the system user token
 * encrypted with the app key — and set by a Hontal admin or `php artisan whatsapp:meta-credentials`,
 * never through .env. The app secret falls back to WHATSAPP_APP_SECRET when that is set.
 *
 * Secrets never leave this class except as request parameters to graph.facebook.com.
 */
class MetaPlatform
{
    /** name => [platform_settings key, secret?] */
    public const FIELDS = [
        'app_id'       => ['whatsapp.meta_app_id', false],
        'config_id'    => ['whatsapp.meta_config_id', false],
        'business_id'  => ['whatsapp.meta_business_id', false],
        'app_secret'   => ['whatsapp.meta_app_secret', true],
        'system_token' => ['whatsapp.meta_system_token', true],
    ];

    /** Embedded Signup version: v4 (business app onboarding switched on with featureType) or v5 (on by default) */
    public const VERSIONS = ['v4', 'v5'];

    private const CACHE_KEY = 'whatsapp.meta_platform';

    public static function appId(): ?string
    {
        return self::values()['app_id'];
    }

    public static function configId(): ?string
    {
        return self::values()['config_id'];
    }

    public static function businessId(): ?string
    {
        return self::values()['business_id'];
    }

    public static function appSecret(): ?string
    {
        return self::values()['app_secret'] ?: (config('whatsapp.app_secret') ?: null);
    }

    public static function systemToken(): ?string
    {
        return self::values()['system_token'];
    }

    public static function version(): string
    {
        $v = (string) PlatformSetting::get('whatsapp.es_version', 'v4');
        return in_array($v, self::VERSIONS, true) ? $v : 'v4';
    }

    /** False while the Meta app is in development / App Review is pending: only people with a role on the app can finish the signup */
    public static function openToMerchants(): bool
    {
        return (bool) PlatformSetting::get('whatsapp.es_open_to_merchants', false);
    }

    /** Embedded Signup can start: the page needs the app and configuration IDs, the server the app secret to exchange the code */
    public static function signupReady(): bool
    {
        return self::appId() && self::configId() && self::appSecret();
    }

    /** appsecret_proof for calls made with the system user token */
    public static function proof(string $token): ?string
    {
        $secret = self::appSecret();
        return $secret ? hash_hmac('sha256', $token, $secret) : null;
    }

    /** Which values are set — never the values of the secrets */
    public static function status(): array
    {
        $values = self::values();
        return [
            'app_id'        => $values['app_id'],
            'config_id'     => $values['config_id'],
            'business_id'   => $values['business_id'],
            'has_app_secret' => (bool) self::appSecret(),
            'app_secret_from_env' => !$values['app_secret'] && (bool) config('whatsapp.app_secret'),
            'has_system_token' => (bool) $values['system_token'],
            'version'       => self::version(),
            'open_to_merchants' => self::openToMerchants(),
            'signup_ready'  => self::signupReady(),
        ];
    }

    /**
     * Saves the given values; an empty string clears one. Returns the names saved.
     *
     * @param array<string, string|null> $values
     */
    public static function save(array $values): array
    {
        $saved = [];
        foreach (self::FIELDS as $name => [$key, $secret]) {
            if (!array_key_exists($name, $values) || $values[$name] === null) {
                continue;
            }
            $value = trim((string) $values[$name]);
            if ($value === '') {
                PlatformSetting::where('key', $key)->delete();
            } else {
                PlatformSetting::set($key, $secret ? Crypt::encryptString($value) : $value, $secret ? 'encrypted' : 'string',
                    $secret ? 'Encrypted — set via the WhatsApp onboarding page or artisan whatsapp:meta-credentials' : null);
            }
            $saved[] = $name;
        }
        Cache::forget(self::CACHE_KEY);
        return $saved;
    }

    public static function setOptions(?string $version, ?bool $openToMerchants): void
    {
        if ($version !== null && in_array($version, self::VERSIONS, true)) {
            PlatformSetting::set('whatsapp.es_version', $version);
        }
        if ($openToMerchants !== null) {
            PlatformSetting::set('whatsapp.es_open_to_merchants', $openToMerchants ? 'true' : 'false', 'boolean');
        }
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, ?string> */
    private static function values(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, 300, function () {
            $rows = PlatformSetting::whereIn('key', array_column(self::FIELDS, 0))->pluck('value', 'key');
            return collect(self::FIELDS)->map(fn ($f) => $rows[$f[0]] ?? null)->all();
        });
        $out = [];
        foreach (self::FIELDS as $name => [, $secret]) {
            $value = $stored[$name] ?? null;
            if ($value !== null && $secret) {
                try {
                    $value = Crypt::decryptString($value);
                } catch (\Throwable) {
                    $value = null; // encrypted with another app key: treat as not set
                }
            }
            $out[$name] = $value !== null && $value !== '' ? $value : null;
        }
        return $out;
    }
}
