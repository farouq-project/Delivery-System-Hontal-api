<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\MetaPlatform;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Saves Hontal's Meta app credentials (for Embedded Signup) from KEY=VALUE lines, read from a
 * file or from STDIN — e.g. piped over SSH from a local file — so they never appear in a
 * command line, the shell history or .env. Prints key names only, never values.
 *
 *   ssh … "php artisan whatsapp:meta-credentials --stdin --check" < meta-es.txt
 */
class WhatsAppMetaCredentials extends Command
{
    protected $signature = 'whatsapp:meta-credentials {file? : KEY=VALUE file} {--stdin : read from STDIN} {--check : verify with Meta after saving} {--only-check : verify what is saved, change nothing}';

    protected $description = "Saves Hontal's Meta app credentials for WhatsApp Embedded Signup (values are never printed)";

    private const KEYS = [
        'META_APP_ID' => 'app_id', 'META_APP_SECRET' => 'app_secret', 'META_CONFIG_ID' => 'config_id',
        'META_BUSINESS_ID' => 'business_id', 'META_SYSTEM_USER_TOKEN' => 'system_token',
    ];

    public function handle(): int
    {
        if (!$this->option('only-check')) {
            $text = $this->option('stdin') ? stream_get_contents(STDIN) : (($f = $this->argument('file')) && is_readable($f) ? file_get_contents($f) : null);
            if ($text === null || $text === false) {
                $this->error('Give a readable file or --stdin.');
                return self::FAILURE;
            }
            $values = [];
            $version = null;
            foreach (preg_split('/\R/', $text) as $n => $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (!str_contains($line, '=')) {
                    $this->warn('Line ' . ($n + 1) . ' has no "=" and was skipped.');
                    continue;
                }
                [$key, $value] = array_map('trim', explode('=', $line, 2));
                $value = trim($value, "\"' ");
                if ($key === 'ES_VERSION') {
                    $version = $value;
                } elseif (isset(self::KEYS[$key])) {
                    $values[self::KEYS[$key]] = $value;
                } else {
                    $this->warn("Unknown key {$key} was skipped.");
                }
            }
            foreach (['app_id', 'config_id', 'business_id'] as $id) {
                if (isset($values[$id]) && $values[$id] !== '' && !preg_match('/^\d{5,30}$/', $values[$id])) {
                    $this->error(array_search($id, self::KEYS) . ' must be digits only. Nothing was saved.');
                    return self::FAILURE;
                }
            }
            $saved = MetaPlatform::save($values);
            MetaPlatform::setOptions($version, null);
            $this->info('Saved: ' . ($saved ? implode(', ', array_map(fn ($s) => array_search($s, self::KEYS), $saved)) : 'nothing'));
        }

        $status = MetaPlatform::status();
        $this->line('App ID ' . ($status['app_id'] ? 'set' : 'missing') . ', configuration ID ' . ($status['config_id'] ? 'set' : 'missing')
            . ', business ID ' . ($status['business_id'] ? 'set' : 'missing') . ', app secret ' . ($status['has_app_secret'] ? 'set' : 'missing')
            . ', system user token ' . ($status['has_system_token'] ? 'set' : 'missing') . ", Embedded Signup {$status['version']}.");

        if ($this->option('check') || $this->option('only-check')) {
            return $this->check();
        }
        return self::SUCCESS;
    }

    /** Asks Meta whether the app secret and the system user token work. Prints names, never secrets. */
    private function check(): int
    {
        $base = rtrim(config('whatsapp.graph_url'), '/') . '/' . config('whatsapp.graph_version') . '/';
        $ok = true;
        $appId = MetaPlatform::appId();
        $secret = MetaPlatform::appSecret();
        if ($appId && $secret) {
            try {
                $r = Http::timeout(20)->acceptJson()->get($base . $appId, ['fields' => 'id,name', 'access_token' => $appId . '|' . $secret]);
                $r->successful() ? $this->info('App ID + app secret: OK (' . ($r->json('name') ?? 'app') . ')')
                    : $this->error('App ID + app secret: rejected (' . ($r->json('error.message') ?? $r->status()) . ')');
                $ok = $ok && $r->successful();
            } catch (\Throwable) {
                $this->error('App ID + app secret: could not reach Meta.');
                $ok = false;
            }
        }
        $token = MetaPlatform::systemToken();
        if ($token) {
            try {
                $r = Http::timeout(20)->acceptJson()->withToken($token)->get($base . 'me', ['fields' => 'id,name', 'appsecret_proof' => MetaPlatform::proof($token)]);
                $r->successful() ? $this->info('System user token: OK (' . ($r->json('name') ?? 'system user') . ')')
                    : $this->error('System user token: rejected (' . ($r->json('error.message') ?? $r->status()) . ')');
                $ok = $ok && $r->successful();
                if ($r->successful() && ($business = MetaPlatform::businessId())) {
                    $b = Http::timeout(20)->acceptJson()->withToken($token)->get($base . $business, ['fields' => 'id,name', 'appsecret_proof' => MetaPlatform::proof($token)]);
                    $b->successful() ? $this->info('Business portfolio: OK (' . ($b->json('name') ?? $business) . ')')
                        : $this->error('Business portfolio: not readable with this token (' . ($b->json('error.message') ?? $b->status()) . ')');
                    $ok = $ok && $b->successful();
                }
            } catch (\Throwable) {
                $this->error('System user token: could not reach Meta.');
                $ok = false;
            }
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
