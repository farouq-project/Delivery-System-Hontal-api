<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\WaAccount;
use App\Models\WaDataAudit;
use App\Models\WaDataSetting;
use App\Models\WaImportBatch;
use App\Models\WaMessage;
use App\Services\ChatData\ChatDataService;
use App\Services\ChatData\ChatImports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Hontal platform admin: a merchant's chat data — overview, imports of WhatsApp chat exports,
 * exports, the shadow-mode / knowledge-base switches and the media limit. Imports and training
 * exports need the merchant's consent; everything is audited.
 */
class ChatDataController extends Controller
{
    public function __construct(private readonly ChatDataService $data, private readonly ChatImports $imports) {}

    public function merchants(): JsonResponse
    {
        $connected = WaAccount::withoutGlobalScopes()->where('status', 'active')->pluck('merchant_id')->flip();
        $settings = WaDataSetting::all()->keyBy('merchant_id');
        $counts = WaMessage::withoutGlobalScopes()->selectRaw('merchant_id, count(*) as n')->groupBy('merchant_id')->pluck('n', 'merchant_id');
        return response()->json(['data' => Merchant::withoutGlobalScopes()->orderBy('company_name')->get(['id', 'company_name'])
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->company_name, 'whatsapp' => isset($connected[$m->id]),
                'messages' => (int) ($counts[$m->id] ?? 0), 'consent' => (bool) ($settings[$m->id]->training_consent ?? false)])]);
    }

    public function show(Merchant $merchant): JsonResponse
    {
        return response()->json(['data' => ['merchant' => ['id' => $merchant->id, 'name' => $merchant->company_name]] + $this->data->overview($merchant->id)]);
    }

    /** Hontal's switches for this merchant (consent and retention are the owner's) */
    public function settings(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'media_limit_mb' => ['sometimes', 'integer', 'min:0', 'max:51200'],
            'shadow_mode'    => ['sometimes', 'boolean'],
            'kb_live'        => ['sometimes', 'boolean'],
        ]);
        $settings = WaDataSetting::for($merchant->id);
        $before = $settings->only(array_keys($data));
        if (!empty($data['shadow_mode']) && !$settings->training_consent) {
            return response()->json(['message' => "Shadow mode uses the merchant's chats: it needs the merchant's consent first."], 422);
        }
        $settings->fill($data)->save();
        \App\Services\BotTraining\KnowledgeBase::forget($merchant->id); // kb_live reaches the bot at once
        WaDataAudit::record($merchant->id, $request->user(), 'settings', null, ['before' => $before, 'after' => $settings->only(array_keys($data))]);
        return $this->show($merchant);
    }

    public function importPreview(Request $request, Merchant $merchant): JsonResponse
    {
        $request->validate([
            'files'      => ['required', 'array', 'min:1', 'max:20'],
            'files.*'    => ['file', 'max:102400', 'mimetypes:text/plain,application/zip,application/x-zip-compressed,application/octet-stream'],
            'date_order' => ['nullable', Rule::in(['dmy', 'mdy'])],
        ]);
        if (!WaDataSetting::for($merchant->id)->training_consent) {
            return response()->json(['message' => 'This merchant has not allowed Hontal to use its chats to improve its bot.'], 422);
        }
        $files = [];
        foreach ($request->file('files') as $file) {
            $files[$file->getClientOriginalName()] = (string) file_get_contents($file->getRealPath());
        }
        try {
            return response()->json(['data' => $this->imports->preview($merchant->id, $request->user(), $files, $request->input('date_order'))]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function importAgain(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'date_order' => ['nullable', Rule::in(['dmy', 'mdy'])]]);
        try {
            return response()->json(['data' => $this->imports->again($data['token'], $merchant->id, $request->user(), $data['date_order'] ?? null)]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function importSave(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'], 'business_senders' => ['required', 'array', 'min:1'], 'business_senders.*' => ['string', 'max:191'],
            'date_order' => ['nullable', Rule::in(['dmy', 'mdy'])],
        ]);
        if (!WaDataSetting::for($merchant->id)->training_consent) {
            return response()->json(['message' => 'This merchant has not allowed Hontal to use its chats to improve its bot.'], 422);
        }
        try {
            $batch = $this->imports->save($data['token'], $merchant->id, $request->user(), $data['business_senders'], $data['date_order'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $batch->only(['id', 'counts', 'first_at', 'last_at'])], 201);
    }

    public function deleteBatch(Request $request, WaImportBatch $batch): JsonResponse
    {
        $merchantId = (int) $batch->merchant_id;
        WaDataAudit::record($merchantId, $request->user(), 'delete_batch', null, ['batch_id' => $batch->id, 'counts' => $batch->counts]);
        $batch->delete();
        return response()->json(['data' => $this->data->overview($merchantId)]);
    }

    public function exportPreview(Request $request, Merchant $merchant): JsonResponse
    {
        try {
            return response()->json(['data' => $this->data->preview($merchant->id, $this->options($request, $merchant))]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function export(Request $request, Merchant $merchant)
    {
        try {
            $options = $this->options($request, $merchant);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return $this->data->download($merchant->id, (string) $merchant->slug, $request->user(), $options);
    }

    private function options(Request $request, Merchant $merchant): array
    {
        $input = $request->validate([
            'purpose'   => ['required', Rule::in(ChatDataService::ADMIN_PURPOSES)],
            'from'      => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'sources'   => ['nullable', 'array'], 'sources.*' => [Rule::in(['live', 'history', 'imported'])],
            'anonymize' => ['nullable', 'boolean'], 'format' => ['nullable', Rule::in(['csv', 'json'])],
        ]);
        return $this->data->options($merchant->id, $input['purpose'], $input);
    }
}
