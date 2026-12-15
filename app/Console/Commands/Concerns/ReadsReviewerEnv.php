<?php

namespace App\Console\Commands\Concerns;

/**
 * REVIEWER_EMAIL, REVIEWER_PASSWORD and DEMO_CUSTOMER_PHONE from the process environment or, with
 * --stdin, from KEY=VALUE lines piped in (e.g. over SSH from a local file) — never from .env,
 * never echoed.
 */
trait ReadsReviewerEnv
{
    private const REVIEWER_KEYS = ['REVIEWER_EMAIL', 'REVIEWER_PASSWORD', 'DEMO_CUSTOMER_PHONE'];

    /** @return array{REVIEWER_EMAIL: ?string, REVIEWER_PASSWORD: ?string, DEMO_CUSTOMER_PHONE: ?string} */
    private function reviewerEnv(): array
    {
        $values = [];
        foreach (self::REVIEWER_KEYS as $key) {
            $v = getenv($key);
            $values[$key] = $v === false || trim($v) === '' ? null : trim($v);
        }
        if ($this->option('stdin')) {
            foreach (preg_split('/\R/', (string) stream_get_contents(STDIN)) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = array_map('trim', explode('=', $line, 2));
                if (in_array($key, self::REVIEWER_KEYS, true) && $value !== '') {
                    $values[$key] = trim($value, "\"'");
                }
            }
        }
        return $values;
    }

    /** An Indonesian or international phone number, or null with a warning */
    private function demoPhone(?string $phone): ?string
    {
        if ($phone === null) {
            $this->warn('DEMO_CUSTOMER_PHONE is not set: the first demo customer gets a fake number too.');
            return null;
        }
        $digits = preg_replace('/[^\d+]/', '', $phone);
        if (!preg_match('/^(\+?62|0)8\d{7,12}$/', $digits)) {
            $this->warn('DEMO_CUSTOMER_PHONE does not look like an Indonesian mobile number and was not used.');
            return null;
        }
        return $digits;
    }
}
