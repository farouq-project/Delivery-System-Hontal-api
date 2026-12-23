<?php

namespace App\Services\ChatData;

use App\Models\WaConversation;
use App\Models\WaContact;
use App\Models\WaDataSetting;
use App\Models\WaHistoryMessage;
use App\Models\WaImportBatch;
use App\Models\WaMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * How long a merchant's chats are kept (wa_data_settings.retention_months, default 12) and the
 * owner's "delete all chats". Chat orders and delivery orders are business records and stay;
 * their messages, media files, history-sync copies, contacts and imported exports go.
 */
final class ChatRetention
{
    /** Deletes what is older than the merchant's retention. Returns rows deleted per kind. */
    public function prune(int $merchantId): array
    {
        $settings = WaDataSetting::for($merchantId);
        $cutoff = now()->subMonths(max(1, $settings->retention_months));
        $deleted = ['messages' => 0, 'history' => 0, 'imports' => 0, 'files' => 0];

        WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('created_at', '<', $cutoff)
            ->select(['id', 'media_path'])->chunkById(500, function ($rows) use (&$deleted) {
                $deleted['files'] += $this->deleteFiles($rows->pluck('media_path')->filter()->all());
                $deleted['messages'] += WaMessage::withoutGlobalScopes()->whereIn('id', $rows->pluck('id'))->delete();
            });
        WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('sent_at', '<', $cutoff)
            ->select(['id', 'media_path'])->chunkById(500, function ($rows) use (&$deleted) {
                $deleted['files'] += $this->deleteFiles($rows->pluck('media_path')->filter()->all());
                $deleted['history'] += WaHistoryMessage::withoutGlobalScopes()->whereIn('id', $rows->pluck('id'))->delete();
            });
        // The ad a chat came from keeps the customer's number: it goes with the chats
        \App\Models\WaAdReferral::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('received_at', '<', $cutoff)->delete();
        // Imported exports often hold old chats: they count from the day they were imported
        $deleted['imports'] = WaImportBatch::where('merchant_id', $merchantId)->where('created_at', '<', $cutoff)->get()
            ->each(fn (WaImportBatch $b) => $b->delete())->count();

        if ($settings->exists) {
            $settings->forceFill(['pruned_at' => now()])->save();
        }
        return $deleted;
    }

    /** "Delete all chats": every message, media file, history copy, contact and import of the merchant */
    public function deleteAll(int $merchantId): array
    {
        $deleted = ['messages' => 0, 'history' => 0, 'contacts' => 0, 'imports' => 0, 'files' => 0];
        DB::transaction(function () use ($merchantId, &$deleted) {
            WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->select(['id', 'media_path'])
                ->chunkById(500, function ($rows) use (&$deleted) {
                    $deleted['messages'] += WaMessage::withoutGlobalScopes()->whereIn('id', $rows->pluck('id'))->delete();
                });
            $deleted['history'] = WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->delete();
            $deleted['contacts'] = WaContact::withoutGlobalScopes()->where('merchant_id', $merchantId)->delete();
            \App\Models\WaAdReferral::withoutGlobalScopes()->where('merchant_id', $merchantId)->delete();
            $deleted['imports'] = WaImportBatch::where('merchant_id', $merchantId)->get()->each(fn (WaImportBatch $b) => $b->delete())->count();
            // Conversations stay (chat orders point to them) without the customer's WhatsApp name or counters
            WaConversation::withoutGlobalScopes()->where('merchant_id', $merchantId)
                ->update(['profile_name' => null, 'unread_count' => 0, 'last_inbound_at' => null, 'last_outbound_at' => null, 'last_message_at' => null]);
            if (class_exists(\App\Services\BotTraining\TrainingData::class)) {
                \App\Services\BotTraining\TrainingData::forgetMerchant($merchantId);
            }
        });
        $disk = Storage::disk(config('intake.proof_disk', 'local'));
        $files = $disk->allFiles("wa-media/{$merchantId}");
        $disk->deleteDirectory("wa-media/{$merchantId}");
        $deleted['files'] = count($files);
        return $deleted;
    }

    private function deleteFiles(array $paths): int
    {
        if (!$paths) {
            return 0;
        }
        $disk = Storage::disk(config('intake.proof_disk', 'local'));
        $disk->delete($paths);
        return count($paths);
    }
}
