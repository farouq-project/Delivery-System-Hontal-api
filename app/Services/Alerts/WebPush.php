<?php

namespace App\Services\Alerts;

use App\Models\PushSubscription;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Web Push with VAPID (RFC 8292) and aes128gcm payload encryption (RFC 8291), using PHP's
 * OpenSSL only. Keys are base64url: the public key is the raw uncompressed P-256 point
 * (65 bytes), the private key the raw 32-byte scalar, as browsers and push libraries use them.
 */
class WebPush
{
    /** DER prefix of a P-256 SubjectPublicKeyInfo; the 65-byte point follows */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function configured(): bool
    {
        return (bool) config('webpush.public_key') && (bool) config('webpush.private_key');
    }

    /** @return array{public: string, private: string} base64url keys for a new VAPID key pair */
    public static function generateKeys(): array
    {
        $ec = openssl_pkey_get_details(self::newKey())['ec'];
        return [
            'public'  => self::b64url("\x04" . self::pad($ec['x']) . self::pad($ec['y'])),
            'private' => self::b64url(self::pad($ec['d'])),
        ];
    }

    /**
     * Sends one encrypted message. Returns the push service's HTTP status (201 = accepted);
     * 404/410 mean the subscription is gone and should be deleted.
     *
     * @return array{ok: bool, status: int, gone: bool, error: ?string}
     */
    public function send(PushSubscription $subscription, array $payload): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'status' => 0, 'gone' => false, 'error' => 'Web push keys are not configured on the server.'];
        }
        $body = $this->encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            self::b64urlDecode($subscription->p256dh), self::b64urlDecode($subscription->auth));

        try {
            $response = Http::withHeaders([
                'Authorization'    => 'vapid t=' . $this->vapidToken($subscription->endpoint) . ', k=' . config('webpush.public_key'),
                'TTL'              => (string) config('webpush.ttl', 21600),
                'Urgency'          => 'high',
                'Content-Encoding' => 'aes128gcm',
            ])->timeout(10)->withBody($body, 'application/octet-stream')->post($subscription->endpoint);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'gone' => false, 'error' => 'Push service unreachable: ' . $e->getMessage()];
        }

        $status = $response->status();
        return [
            'ok'     => $response->successful(),
            'status' => $status,
            'gone'   => in_array($status, [404, 410], true),
            'error'  => $response->successful() ? null : mb_substr("HTTP {$status} " . trim($response->body()), 0, 300),
        ];
    }

    /** RFC 8291: the message body, encrypted for the subscription's key and auth secret. */
    public function encrypt(string $plaintext, string $userPublic, string $userAuth, ?string $salt = null, $localKey = null): string
    {
        if (strlen($userPublic) !== 65 || strlen($userAuth) !== 16) {
            throw new RuntimeException('Invalid push subscription keys.');
        }
        $localKey ??= self::newKey();
        $ec = openssl_pkey_get_details($localKey)['ec'];
        $localPublic = "\x04" . self::pad($ec['x']) . self::pad($ec['y']);

        $shared = openssl_pkey_derive(self::publicKeyFromPoint($userPublic), $localKey);
        if ($shared === false || strlen($shared) !== 32) {
            throw new RuntimeException('Key agreement failed.');
        }
        $salt ??= random_bytes(16);

        $ikm   = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $userPublic . $localPublic, $userAuth);
        $cek   = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        // A single record: the plaintext and the 0x02 delimiter of the last record
        $cipher = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt . pack('N', 4096) . chr(65) . $localPublic . $cipher . $tag;
    }

    /** RFC 8292: a JWT for the endpoint's origin, signed with the VAPID private key (ES256). */
    public function vapidToken(string $endpoint, ?int $expires = null): string
    {
        $parts = parse_url($endpoint);
        $header = self::b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64url(json_encode([
            'aud' => $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
            'exp' => $expires ?? time() + 12 * 3600,
            'sub' => config('webpush.subject'),
        ], JSON_UNESCAPED_SLASHES));

        if (!openssl_sign("{$header}.{$claims}", $der, self::privateKey(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the VAPID token.');
        }
        return "{$header}.{$claims}." . self::b64url(self::derSignatureToRaw($der));
    }

    /** The VAPID private key as an OpenSSL key (SEC1 DER built from the raw scalar and public point). */
    private static function privateKey()
    {
        $d = self::b64urlDecode((string) config('webpush.private_key'));
        $public = self::b64urlDecode((string) config('webpush.public_key'));
        $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $public;
        $key = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
        if (!$key) {
            throw new RuntimeException('The VAPID private key is invalid.');
        }
        return $key;
    }

    public static function publicKeyFromPoint(string $point)
    {
        $der = hex2bin(self::P256_SPKI_PREFIX) . $point;
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
        if (!$key) {
            throw new RuntimeException('Invalid P-256 public key.');
        }
        return $key;
    }

    /** ECDSA DER (SEQUENCE of two INTEGERs) to the 64-byte r||s form JWTs use. */
    private static function derSignatureToRaw(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7f) : 0);
        $int = function () use ($der, &$offset): string {
            $length = ord($der[$offset + 1]);
            $value = substr($der, $offset + 2, $length);
            $offset += 2 + $length;
            return str_pad(ltrim($value, "\0"), 32, "\0", STR_PAD_LEFT);
        };
        return $int() . $int();
    }

    /** A new P-256 key. Windows PHP needs its bundled openssl.cnf for this; Linux does not. */
    public static function newKey()
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = openssl_pkey_new($options);
        $bundled = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
        if ($key === false && PHP_OS_FAMILY === 'Windows' && is_file($bundled)) {
            $key = openssl_pkey_new($options + ['config' => $bundled]);
        }
        if ($key === false) {
            throw new RuntimeException('Could not create a P-256 key: ' . openssl_error_string());
        }
        return $key;
    }

    private static function pad(string $bytes): string
    {
        return str_pad($bytes, 32, "\0", STR_PAD_LEFT);
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4));
    }
}
