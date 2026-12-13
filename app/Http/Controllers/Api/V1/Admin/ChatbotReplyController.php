<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatbotReply;
use App\Models\Merchant;
use App\Models\TenantWaSetting;
use App\Services\Intake\ChatbotReplyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hontal's side of the owners' chatbot texts: which merchants see the page, and the changes
 * waiting for approval.
 */
class ChatbotReplyController extends Controller
{
    public function __construct(private readonly ChatbotReplyService $service) {}

    /** Every merchant: whether the page is shown, the bot is on, and how many changes wait */
    public function merchants(): JsonResponse
    {
        $waiting = ChatbotReply::withoutGlobalScopes()->whereNotNull('pending_action')->selectRaw('merchant_id, count(*) as n')->groupBy('merchant_id')->pluck('n', 'merchant_id');
        $rows = Merchant::withoutGlobalScopes()->orderBy('company_name')->get(['id', 'company_name'])->map(fn (Merchant $m) => [
            'id' => $m->id, 'name' => $m->company_name, 'visible' => $this->service->isVisible($m->id),
            'bot_on' => TenantWaSetting::forMerchant($m->id)->intakes(), 'pending' => (int) ($waiting[$m->id] ?? 0),
        ]);
        return response()->json(['data' => $rows]);
    }

    /** The changes waiting for approval (all merchants, or one) */
    public function pending(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->pending($request->integer('merchant_id') ?: null)]);
    }

    /** One merchant: the page's visibility and its history, and everything on the owner's page */
    public function merchant(int $merchant): JsonResponse
    {
        $m = Merchant::withoutGlobalScopes()->findOrFail($merchant);
        return response()->json(['data' => [
            'merchant' => ['id' => $m->id, 'name' => $m->company_name], 'visible' => $this->service->isVisible($m->id),
            'history' => $this->service->history($m->id), 'overview' => $this->service->overview($m->id),
        ]]);
    }

    public function visibility(Request $request, int $merchant): JsonResponse
    {
        $data = $request->validate(['visible' => 'required|boolean', 'reason' => 'nullable|string|max:500']);
        return response()->json(['data' => $this->service->setVisible($merchant, (bool) $data['visible'], $data['reason'] ?? null, $request->user())]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->service->approve(ChatbotReply::withoutGlobalScopes()->findOrFail($id), $request->user());
        return response()->json(['data' => $this->service->pending()]);
    }

    /** Approve the selected changes at once */
    public function approveMany(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer']);
        $this->service->approveMany($data['ids'], $request->user());
        return response()->json(['data' => $this->service->pending()]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => 'required|string|min:3|max:500']);
        $this->service->reject(ChatbotReply::withoutGlobalScopes()->findOrFail($id), $request->user(), $data['note']);
        return response()->json(['data' => $this->service->pending()]);
    }
}
