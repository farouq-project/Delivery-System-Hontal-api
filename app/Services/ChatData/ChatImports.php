<?php

namespace App\Services\ChatData;

use App\Models\User;
use App\Models\WaDataAudit;
use App\Models\WaImportBatch;
use App\Models\WaImportedMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imports WhatsApp "Export chat" files for one merchant in two steps: a preview (counts, senders,
 * dates, a sample; the extracted chat text waits 30 minutes, privately, for the second step), then
 * saving with the sender names that are the business. Imported chats are their own dataset, never
 * mixed into live conversations.
 */
final class ChatImports
{
    private const TTL_MINUTES = 30;

    public function __construct(private readonly ChatImportParser $parser = new ChatImportParser()) {}

    /** @param array<string, string> $files */
    public function preview(int $merchantId, User $user, array $files, ?string $dateOrder = null): array
    {
        $chats = $this->parser->extract($files);
        $parsed = $this->parser->parseChats($chats, $dateOrder);
        $token = Str::random(40);
        Cache::put($this->key($token), ['merchant_id' => $merchantId, 'user_id' => $user->id, 'files' => array_keys($files), 'chats' => $chats], now()->addMinutes(self::TTL_MINUTES));
        return ['token' => $token, 'files' => array_keys($files)] + $this->summary($parsed);
    }

    /** Re-reads the cached chats (e.g. with another date order) without uploading again */
    public function again(string $token, int $merchantId, User $user, ?string $dateOrder): array
    {
        $cached = $this->cached($token, $merchantId, $user);
        return ['token' => $token, 'files' => $cached['files']] + $this->summary($this->parser->parseChats($cached['chats'], $dateOrder));
    }

    /**
     * @param list<string> $businessSenders sender names that are the business (everyone else is a customer)
     */
    public function save(string $token, int $merchantId, User $user, array $businessSenders, ?string $dateOrder): WaImportBatch
    {
        $cached = $this->cached($token, $merchantId, $user);
        $parsed = $this->parser->parseChats($cached['chats'], $dateOrder);
        $business = array_map(fn ($n) => mb_strtolower(trim($n)), $businessSenders);
        if (!$business) {
            throw new RuntimeException('Choose which sender is the business.');
        }

        $batch = DB::transaction(function () use ($parsed, $merchantId, $user, $business, $businessSenders, $cached) {
            $counts = ['messages' => 0, 'customer' => 0, 'business' => 0, 'system' => 0, 'media' => 0, 'threads' => count($parsed['threads'])];
            $first = $last = null;
            $batch = WaImportBatch::create([
                'merchant_id' => $merchantId, 'uploaded_by' => $user->id, 'purpose' => 'training', 'files' => $cached['files'],
                'chat_title' => count($parsed['threads']) === 1 ? mb_substr($parsed['threads'][0]['title'], 0, 191) : count($parsed['threads']) . ' chats',
                'business_senders' => array_values($businessSenders), 'date_order' => $parsed['date_order'], 'counts' => [],
            ]);
            foreach ($parsed['threads'] as $thread) {
                $rows = [];
                foreach ($thread['messages'] as $i => $m) {
                    $role = $m['type'] === 'system' ? 'system' : (in_array(mb_strtolower((string) $m['sender']), $business, true) ? 'business' : 'customer');
                    $counts['messages']++;
                    $counts[$role]++;
                    $counts['media'] += $m['type'] === 'media' ? 1 : 0;
                    if ($m['sent_at']) {
                        $first = $first === null || $m['sent_at'] < $first ? $m['sent_at'] : $first;
                        $last = $last === null || $m['sent_at'] > $last ? $m['sent_at'] : $last;
                    }
                    $rows[] = [
                        'batch_id' => $batch->id, 'merchant_id' => $merchantId, 'thread' => mb_substr($thread['title'], 0, 191), 'position' => $i,
                        'sent_at' => $m['sent_at'], 'sender_role' => $role, 'sender_name' => $m['sender'] ? mb_substr($m['sender'], 0, 191) : null,
                        'type' => $m['type'], 'body' => $m['body'], 'media_name' => $m['media'] ? mb_substr($m['media'], 0, 255) : null, 'created_at' => now(),
                    ];
                }
                foreach (array_chunk($rows, 500) as $chunk) {
                    WaImportedMessage::insert($chunk);
                }
            }
            $batch->update(['counts' => $counts, 'first_at' => $first, 'last_at' => $last]);
            return $batch;
        });
        Cache::forget($this->key($token));
        WaDataAudit::record($merchantId, $user, 'import', 'training', [
            'batch_id' => $batch->id, 'files' => $cached['files'], 'counts' => $batch->counts, 'date_order' => $batch->date_order,
            'first_at' => $batch->first_at?->toDateTimeString(), 'last_at' => $batch->last_at?->toDateTimeString(),
        ]);
        return $batch;
    }

    private function summary(array $parsed): array
    {
        $types = ['text' => 0, 'media' => 0, 'deleted' => 0, 'system' => 0];
        $messages = 0;
        $first = $last = null;
        $sample = [];
        foreach ($parsed['threads'] as $thread) {
            foreach ($thread['messages'] as $m) {
                $messages++;
                $types[$m['type']] = ($types[$m['type']] ?? 0) + 1;
                if ($m['sent_at']) {
                    $first = $first === null || $m['sent_at'] < $first ? $m['sent_at'] : $first;
                    $last = $last === null || $m['sent_at'] > $last ? $m['sent_at'] : $last;
                }
                if (count($sample) < 25) {
                    $sample[] = ['thread' => $thread['title'], 'sent_at' => $m['sent_at'], 'sender' => $m['sender'], 'type' => $m['type'], 'body' => mb_substr($m['body'], 0, 300)];
                }
            }
        }
        return [
            'threads' => array_map(fn ($t) => ['title' => $t['title'], 'file' => $t['file'], 'messages' => count($t['messages'])], $parsed['threads']),
            'messages' => $messages, 'types' => $types, 'senders' => collect($parsed['senders'])->map(fn ($n, $name) => ['name' => $name, 'messages' => $n])->values(),
            'suggested_business' => ChatImportParser::suggestBusiness($parsed), 'date_order' => $parsed['date_order'], 'ambiguous' => $parsed['ambiguous'],
            'first_at' => $first, 'last_at' => $last, 'sample' => $sample, 'warnings' => $parsed['warnings'],
        ];
    }

    private function cached(string $token, int $merchantId, User $user): array
    {
        $cached = Cache::get($this->key($token));
        if (!$cached || (int) $cached['merchant_id'] !== $merchantId || (int) $cached['user_id'] !== (int) $user->id) {
            throw new RuntimeException('This preview has expired. Upload the files again.');
        }
        return $cached;
    }

    private function key(string $token): string
    {
        return 'chat-import:' . hash('sha256', $token);
    }
}
