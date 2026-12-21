<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\WaDataAudit;
use App\Models\WaDataSetting;
use App\Services\ChatData\ChatDataService;
use App\Services\ChatData\ChatRetention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * The merchant owner's chat data: consent for Hontal to use the chats to improve this merchant's
 * own bot (default OFF), how long chats are kept, a copy of their own chats, and "delete all chats".
 */
class ChatDataController extends Controller
{
    public function __construct(private readonly ChatDataService $data) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->data->overview($this->merchant($request)->id)]);
    }

    public function settings(Request $request): JsonResponse
    {
        $merchant = $this->merchant($request);
        $data = $request->validate([
            'training_consent' => ['sometimes', 'boolean'],
            'retention_months' => ['sometimes', 'integer', Rule::in([3, 6, 12, 24, 36])],
        ]);
        $settings = WaDataSetting::for($merchant->id);
        $before = $settings->only(array_keys($data));
        $settings->fill($data);
        if (array_key_exists('training_consent', $data) && $settings->isDirty('training_consent')) {
            $settings->consent_changed_at = now();
            $settings->consent_changed_by = $request->user()->id;
        }
        $settings->save();
        WaDataAudit::record($merchant->id, $request->user(), 'settings', null, ['before' => $before, 'after' => $settings->only(array_keys($data))]);
        return $this->show($request);
    }

    public function exportPreview(Request $request): JsonResponse
    {
        $merchant = $this->merchant($request);
        try {
            return response()->json(['data' => $this->data->preview($merchant->id, $this->options($request, $merchant))]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function export(Request $request)
    {
        $merchant = $this->merchant($request);
        try {
            $options = $this->options($request, $merchant);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return $this->data->download($merchant->id, (string) $merchant->slug, $request->user(), $options);
    }

    /** Deletes every chat of the merchant; the owner types the business name to confirm */
    public function deleteAll(Request $request, ChatRetention $retention): JsonResponse
    {
        $merchant = $this->merchant($request);
        $request->validate(['confirm' => ['required', 'string']]);
        if (mb_strtolower(trim($request->input('confirm'))) !== mb_strtolower(trim((string) $merchant->company_name))) {
            return response()->json(['message' => 'Type the business name exactly to confirm.'], 422);
        }
        $deleted = $retention->deleteAll($merchant->id);
        WaDataAudit::record($merchant->id, $request->user(), 'delete_all', null, ['deleted' => $deleted]);
        return response()->json(['data' => $this->data->overview($merchant->id), 'deleted' => $deleted]);
    }

    private function options(Request $request, Merchant $merchant): array
    {
        $input = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'sources' => ['nullable', 'array'], 'sources.*' => [Rule::in(['live', 'history', 'imported'])],
            'anonymize' => ['nullable', 'boolean'], 'format' => ['nullable', Rule::in(['csv', 'json'])],
        ]);
        return $this->data->options($merchant->id, 'owner_copy', $input);
    }

    private function merchant(Request $request): Merchant
    {
        $id = $request->user()->merchant_id;
        abort_unless($id, 422, 'This needs a merchant account.');
        return Merchant::withoutGlobalScopes()->findOrFail($id);
    }
}
