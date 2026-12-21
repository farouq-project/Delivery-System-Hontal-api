<?php

namespace App\Jobs;

use App\Models\Scopes\MerchantScope;
use App\Models\WaAccount;
use App\Models\WaDataSetting;
use App\Models\WaHistoryMessage;
use App\Models\WaMessage;
use App\Services\ChatData\ChatText;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps a copy of a photo, voice note, video, document or sticker a customer (or the business,
 * from the WhatsApp Business app) sent. Meta keeps media for a limited time and its download links
 * last minutes, so this runs on the WhatsApp queue right after the webhook. Stored privately as
 * wa-media/{merchant}/{yyyy}/{mm}/{message id}.{ext} (history sync: wa-media/{merchant}/history/…);
 * skipped once the merchant's limit is reached.
 */
class DownloadWhatsAppMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @param string $source "live" (wa_messages) or "history" (wa_history_messages, the coexistence sync) */
    public function __construct(public int $messageId, public string $source = 'live')
    {
        $this->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(WhatsAppClient $client): void
    {
        $history = $this->source === 'history';
        $message = ($history ? WaHistoryMessage::withoutGlobalScope(MerchantScope::class) : WaMessage::withoutGlobalScope(MerchantScope::class))
            ->find($this->messageId);
        if (!$message || $message->media_status === 'stored') {
            return;
        }
        $mediaId = ChatText::mediaId((string) $message->type, $message->payload);
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($message->wa_account_id);
        if (!$mediaId || !$account) {
            $message->forceFill(['media_status' => 'unavailable'])->saveQuietly();
            return;
        }

        $limit = WaDataSetting::for((int) $message->merchant_id)->media_limit_mb * 1024 * 1024;
        $used = self::used((int) $message->merchant_id);
        if ($used >= $limit) {
            $message->forceFill(['media_status' => 'over_limit'])->saveQuietly();
            return;
        }

        try {
            $file = $client->downloadMedia($account, $mediaId);
        } catch (\Throwable $e) {
            if ($this->attempts() >= $this->tries) {
                $message->forceFill(['media_status' => 'failed'])->saveQuietly();
                return;
            }
            throw $e; // retried
        }
        $path = sprintf('wa-media/%d/%s%s/%d.%s', $message->merchant_id, $history ? 'history/' : '', $message->created_at?->format('Y/m') ?? now()->format('Y/m'),
            $message->id, self::extension($file['mime'], (string) $message->type));
        Storage::disk(config('intake.proof_disk', 'local'))->put($path, $file['body']);
        $message->forceFill([
            'media_path' => $path, 'media_mime' => mb_substr($file['mime'], 0, 100), 'media_size' => strlen($file['body']), 'media_status' => 'stored',
        ])->saveQuietly();
    }

    /** Bytes of media the merchant keeps (live and history) */
    public static function used(int $merchantId): int
    {
        return (int) WaMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->sum('media_size')
            + (int) WaHistoryMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->sum('media_size');
    }

    public static function extension(string $mime, string $type): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        return match (true) {
            str_contains($mime, 'jpeg'), str_contains($mime, 'jpg') => 'jpg',
            str_contains($mime, 'png') => 'png', str_contains($mime, 'webp') => 'webp', str_contains($mime, 'pdf') => 'pdf',
            str_contains($mime, 'ogg') => 'ogg', str_contains($mime, 'mpeg') => $type === 'video' ? 'mpeg' : 'mp3',
            str_contains($mime, 'aac') => 'aac', str_contains($mime, 'amr') => 'amr', str_contains($mime, 'mp4') => $type === 'video' ? 'mp4' : 'm4a',
            str_contains($mime, '3gpp') => '3gp', str_contains($mime, 'msword') => 'doc', str_contains($mime, 'officedocument.word') => 'docx',
            str_contains($mime, 'officedocument.spreadsheet') => 'xlsx', str_contains($mime, 'excel') => 'xls', str_contains($mime, 'text/plain') => 'txt',
            default => 'bin',
        };
    }
}
