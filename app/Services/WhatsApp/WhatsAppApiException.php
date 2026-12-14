<?php

namespace App\Services\WhatsApp;

use RuntimeException;

/**
 * An error from the WhatsApp Cloud API. `retryable` is true for rate limits, Meta-side
 * outages and network problems; false for errors a retry cannot fix (bad number, template
 * not approved, invalid token, recipient not allowed on a test number …).
 */
class WhatsAppApiException extends RuntimeException
{
    // https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes
    private const RETRYABLE_CODES = [1, 2, 4, 80007, 130429, 131000, 131016, 131056, 133004];

    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,
        public readonly int $httpStatus = 0,
        public readonly bool $retryable = false,
        public readonly ?int $subcode = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(int $status, ?array $body): self
    {
        $error   = $body['error'] ?? [];
        $code    = isset($error['code']) ? (int) $error['code'] : null;
        $details = $error['error_data']['details'] ?? null;
        $message = trim(($error['message'] ?? "HTTP {$status}") . ($details ? " — {$details}" : ''));

        $retryable = $status === 429 || $status >= 500 || ($code !== null && in_array($code, self::RETRYABLE_CODES, true));

        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;

        return new self($message, $code !== null ? (string) $code : null, $status, $retryable, $subcode);
    }
}
