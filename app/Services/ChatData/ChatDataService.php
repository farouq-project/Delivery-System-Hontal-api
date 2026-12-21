<?php

namespace App\Services\ChatData;

use App\Models\User;
use App\Models\WaDataAudit;
use App\Models\WaDataSetting;
use App\Models\WaHistoryMessage;
use App\Models\WaImportBatch;
use App\Models\WaImportedMessage;
use App\Models\WaMessage;
use Carbon\Carbon;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What platform admins and merchant owners do with a merchant's chats: an overview, exports
 * (preview with a sample, then CSV or JSON), and the rules around them.
 *
 * Purposes: "training" (to improve this merchant's own bot: needs the merchant's consent and is
 * always anonymized), "merchant_request" (a Hontal admin exporting at the merchant's request) and
 * "owner_copy" (the owner's own copy). Every export is audited.
 */
final class ChatDataService
{
    public const ADMIN_PURPOSES = ['training', 'merchant_request'];

    public function __construct(private readonly ChatExporter $exporter) {}

    public function overview(int $merchantId): array
    {
        $settings = WaDataSetting::for($merchantId);
        return [
            'settings' => $settings->only(['training_consent', 'consent_changed_at', 'retention_months', 'media_limit_mb', 'shadow_mode', 'kb_live', 'pruned_at']),
            'counts' => [
                'live' => WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
                'live_customers' => WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('direction', 'inbound')->count(),
                'history' => WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->count(),
                'imported' => WaImportedMessage::where('merchant_id', $merchantId)->count(),
                'media_files' => WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('media_status', 'stored')->count()
                    + WaHistoryMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('media_status', 'stored')->count(),
                'media_mb' => round(\App\Jobs\DownloadWhatsAppMedia::used($merchantId) / 1048576, 1),
                'first_at' => WaMessage::withoutGlobalScopes()->where('merchant_id', $merchantId)->min('created_at'),
            ],
            'batches' => WaImportBatch::where('merchant_id', $merchantId)->latest('id')->limit(50)->get()
                ->map(fn (WaImportBatch $b) => $b->only(['id', 'files', 'chat_title', 'business_senders', 'counts', 'first_at', 'last_at', 'created_at'])),
            'audits' => WaDataAudit::with('user:id,name,email')->where('merchant_id', $merchantId)->latest('id')->limit(50)->get()
                ->map(fn (WaDataAudit $a) => ['id' => $a->id, 'action' => $a->action, 'purpose' => $a->purpose, 'details' => $a->details,
                    'by' => $a->user ? "{$a->user->name} ({$a->actor_role})" : $a->actor_role, 'at' => $a->created_at]),
        ];
    }

    /**
     * Checks an export request and returns its normalised options.
     *
     * @throws RuntimeException
     */
    public function options(int $merchantId, string $purpose, array $input): array
    {
        $from = Carbon::parse($input['from'] ?? now()->subMonths(12), 'Asia/Jakarta')->startOfDay();
        $to = Carbon::parse($input['to'] ?? now(), 'Asia/Jakarta')->endOfDay();
        if ($from->gt($to)) {
            throw new RuntimeException('The start date is after the end date.');
        }
        $sources = array_values(array_intersect(ChatExporter::SOURCES, (array) ($input['sources'] ?? ChatExporter::SOURCES))) ?: ChatExporter::SOURCES;
        $anonymize = array_key_exists('anonymize', $input) ? (bool) $input['anonymize'] : true;
        if ($purpose === 'training') {
            if (!WaDataSetting::for($merchantId)->training_consent) {
                throw new RuntimeException('This merchant has not allowed Hontal to use its chats to improve its bot.');
            }
            $anonymize = true; // anything used for training or sent to an AI is anonymized
        }
        return ['from' => $from, 'to' => $to, 'sources' => $sources, 'anonymize' => $anonymize,
                'format' => ($input['format'] ?? 'csv') === 'json' ? 'json' : 'csv', 'purpose' => $purpose];
    }

    public function preview(int $merchantId, array $o): array
    {
        $sample = [];
        foreach ($this->exporter->rows($merchantId, $o['from'], $o['to'], $o['sources'], $o['anonymize']) as $row) {
            $sample[] = $row;
            if (count($sample) >= 30) {
                break;
            }
        }
        return ['total' => $this->exporter->count($merchantId, $o['from'], $o['to'], $o['sources']), 'anonymized' => $o['anonymize'],
                'columns' => ChatExporter::COLUMNS, 'sample' => $sample];
    }

    public function download(int $merchantId, string $merchantSlug, User $user, array $o): StreamedResponse
    {
        $rows = $this->exporter->count($merchantId, $o['from'], $o['to'], $o['sources']);
        WaDataAudit::record($merchantId, $user, 'export', $o['purpose'], [
            'from' => $o['from']->toDateString(), 'to' => $o['to']->toDateString(), 'sources' => $o['sources'],
            'anonymized' => $o['anonymize'], 'format' => $o['format'], 'rows' => $rows,
        ]);
        $name = sprintf('chats-%s-%s-%s%s.%s', $merchantSlug, $o['from']->format('Ymd'), $o['to']->format('Ymd'), $o['anonymize'] ? '-anon' : '', $o['format']);
        $exporter = $this->exporter;
        return response()->streamDownload(function () use ($exporter, $merchantId, $o) {
            $out = fopen('php://output', 'w');
            if ($o['format'] === 'csv') {
                fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8
                fputcsv($out, ChatExporter::COLUMNS);
                foreach ($exporter->rows($merchantId, $o['from'], $o['to'], $o['sources'], $o['anonymize']) as $row) {
                    fputcsv($out, array_map(fn ($c) => $row[$c], ChatExporter::COLUMNS));
                }
            } else {
                fwrite($out, '[');
                $first = true;
                foreach ($exporter->rows($merchantId, $o['from'], $o['to'], $o['sources'], $o['anonymize']) as $row) {
                    fwrite($out, ($first ? "\n" : ",\n") . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $first = false;
                }
                fwrite($out, "\n]\n");
            }
            fclose($out);
        }, $name, ['Content-Type' => $o['format'] === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json', 'Cache-Control' => 'no-store']);
    }
}
