<?php

namespace App\Console\Commands;

use App\Services\Alerts\WebPush;
use Illuminate\Console\Command;

/**
 * VAPID keys for web push. --write-env appends them to .env (only when neither key is set yet,
 * never changing an existing line) and prints no key.
 */
class WebPushKeys extends Command
{
    protected $signature = 'webpush:keys {--write-env : Append the new keys to .env without printing them}';

    protected $description = 'Generate VAPID keys for web push admin alerts';

    public function handle(): int
    {
        $keys = WebPush::generateKeys();

        if (!$this->option('write-env')) {
            $this->line('WEBPUSH_VAPID_PUBLIC_KEY=' . $keys['public']);
            $this->line('WEBPUSH_VAPID_PRIVATE_KEY=' . $keys['private']);
            return self::SUCCESS;
        }

        $path = base_path('.env');
        $env = is_file($path) ? (string) file_get_contents($path) : null;
        if ($env === null) {
            $this->error('No .env file.');
            return self::FAILURE;
        }
        if (preg_match('/^WEBPUSH_VAPID_(PUBLIC|PRIVATE)_KEY=/m', $env)) {
            $this->error('Web push keys are already in .env; nothing changed.');
            return self::FAILURE;
        }
        if ($env !== '' && !str_ends_with($env, "\n")) {
            $this->error('.env does not end with a line break; nothing changed.');
            return self::FAILURE;
        }

        file_put_contents($path, "WEBPUSH_VAPID_PUBLIC_KEY={$keys['public']}\nWEBPUSH_VAPID_PRIVATE_KEY={$keys['private']}\n", FILE_APPEND | LOCK_EX);
        $this->info('Added WEBPUSH_VAPID_PUBLIC_KEY and WEBPUSH_VAPID_PRIVATE_KEY to .env. Run `php artisan optimize` next.');
        return self::SUCCESS;
    }
}
