<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessIntake;
use App\Models\AiUsageLog;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Intake\IntakeEngine;
use App\Services\Intake\IntakeException;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\UnansweredWatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Chat orders": the orders the bot is collecting in WhatsApp chats, and what the admins do with
 * them — start one from a recent chat, price unknown items, accept a location outside the
 * radius, check a transfer and mark it paid (owner and admin only), resume or cancel the bot.
 */
class WhatsAppIntakeController extends Controller
{
    /** Who may mark a transfer as paid */
    public const PAY_ROLES = ['merchant_owner', 'dispatcher'];

    public function __construct(private readonly IntakeEngine $engine) {}

    public function index(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $status = $request->query('status', 'active');
        $intakes = WaIntake::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->when($status === 'active', fn ($q) => $q->whereNotIn('status', WaIntake::CLOSED))
            ->when($status === 'closed', fn ($q) => $q->whereIn('status', WaIntake::CLOSED))
            ->orderByDesc('updated_at')->limit(100)->get();

        return response()->json(['data' => [
            'intakes'  => $intakes->map(fn ($i) => $this->row($i))->values(),
            'enabled'  => TenantWaSetting::forMerchant($merchantId)->intakes(),
            'timezone' => UnansweredWatcher::timezone($merchantId),
            'usage'    => $this->usage($merchantId),
        ]]);
    }

    public function show(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        $messages = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $i->wa_conversation_id)
            ->where(fn ($q) => $q->where('wa_intake_id', $i->id)->orWhere(fn ($q) => $q->where('event', 'app_reply')
                ->where('created_at', '>=', $i->created_at)->when($i->closed_at, fn ($q) => $q->where('created_at', '<=', $i->closed_at))))
            ->orderBy('id')->limit(200)->get(['id', 'direction', 'event', 'type', 'body', 'status', 'created_at']);

        return response()->json(['data' => $this->row($i) + [
            'messages' => $messages,
            'timezone' => UnansweredWatcher::timezone((int) $i->merchant_id),
        ]]);
    }

    /** Recent chats, to start an order in one */
    public function chats(Request $request): JsonResponse
    {
        $merchantId = $this->merchantId($request);
        $admin = PhoneNumber::toWaId(TenantWaSetting::forMerchant($merchantId)->admin_wa_number);
        $chats = WaConversation::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->whereNotNull('last_inbound_at')->when($admin, fn ($q) => $q->where('wa_id', '<>', $admin))
            ->orderByDesc('last_inbound_at')->limit(30)->get();
        $customers = Customer::withoutGlobalScope(MerchantScope::class)->whereIn('id', $chats->pluck('customer_id')->filter())->pluck('customer_name', 'id');
        $intakes = WaIntake::withoutGlobalScope(MerchantScope::class)->whereIn('wa_conversation_id', $chats->pluck('id'))
            ->whereNotIn('status', WaIntake::CLOSED)->get()->keyBy('wa_conversation_id');
        $last = WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', WaMessage::withoutGlobalScope(MerchantScope::class)
            ->whereIn('wa_conversation_id', $chats->pluck('id'))->where('direction', 'inbound')->selectRaw('MAX(id)')->groupBy('wa_conversation_id'))
            ->get(['wa_conversation_id', 'body'])->keyBy('wa_conversation_id');

        return response()->json(['data' => [
            'chats' => $chats->map(fn (WaConversation $c) => [
                'id' => $c->id, 'name' => $customers[$c->customer_id] ?? $c->profile_name, 'is_customer' => (bool) $c->customer_id,
                'phone' => PhoneNumber::display($c->wa_id), 'last_inbound_at' => $c->last_inbound_at, 'window_open' => $c->windowOpen(),
                'last_message' => $last[$c->id]->body ?? null,
                'intake' => isset($intakes[$c->id]) ? ['id' => $intakes[$c->id]->ulid, 'status' => $intakes[$c->id]->status] : null,
            ])->values(),
            'enabled' => TenantWaSetting::forMerchant($merchantId)->intakes(),
            'timezone' => UnansweredWatcher::timezone($merchantId),
        ]]);
    }

    /** The "Start order" button */
    public function start(Request $request, WaConversation $conversation): JsonResponse
    {
        abort_unless((int) $conversation->merchant_id === $this->merchantId($request), 404);
        try {
            $intake = $this->engine->start($conversation, 'button', $request->user());
        } catch (IntakeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        ProcessIntake::dispatchAfterResponse($intake->id);
        return response()->json(['data' => $this->row($intake)], 201);
    }

    public function setPrices(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        $data = $request->validate(['prices' => 'required|array|min:1', 'prices.*' => 'required|numeric|min:1|max:100000000']);
        return $this->act(fn () => $this->engine->setPrices($i, $data['prices']), $i);
    }

    public function approveArea(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        return $this->act(fn () => $this->engine->approveArea($i), $i);
    }

    public function markPaid(Request $request, string $intake): JsonResponse
    {
        abort_unless(in_array($request->user()->role, self::PAY_ROLES, true), 403, 'Only the owner or an admin can mark a payment as received.');
        $i = $this->find($request, $intake);
        return $this->act(fn () => $this->engine->markPaid($i, $request->user()), $i);
    }

    public function resume(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        $response = $this->act(fn () => $this->engine->resume($i), $i);
        if ($response->status() === 200) {
            ProcessIntake::dispatchAfterResponse($i->id, true);
        }
        return $response;
    }

    public function cancel(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        return $this->act(fn () => $this->engine->cancelByAdmin($i), $i);
    }

    /** The transfer proof photo the customer sent */
    public function proof(Request $request, string $intake): Response
    {
        $i = $this->find($request, $intake);
        $disk = Storage::disk(config('intake.proof_disk', 'local'));
        abort_unless($i->payment_proof_path && $disk->exists($i->payment_proof_path), 404, 'No proof photo stored.');
        return $disk->response($i->payment_proof_path, null, ['Cache-Control' => 'private, max-age=300']);
    }

    private function act(callable $action, WaIntake $intake): JsonResponse
    {
        try {
            $action();
        } catch (IntakeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->row($intake->fresh())]);
    }

    private function find(Request $request, string $ulid): WaIntake
    {
        return WaIntake::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $this->merchantId($request))
            ->where('ulid', $ulid)->firstOrFail();
    }

    private function merchantId(Request $request): int
    {
        $id = (int) $request->user()->merchant_id;
        abort_unless($id, 422, 'This needs a merchant account.');
        return $id;
    }

    private function usage(int $merchantId): array
    {
        $settings = TenantWaSetting::forMerchant($merchantId);
        return [
            'spent_usd'  => round(AiUsageLog::spentThisMonth($merchantId, UnansweredWatcher::timezone($merchantId)), 4),
            'budget_usd' => (float) ($settings->intake_ai_budget_usd ?? config('intake.default_budget_usd')),
        ];
    }

    private function row(WaIntake $i): array
    {
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($i->wa_conversation_id);
        $order = $i->order_id ? DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($i->order_id, ['id', 'order_number', 'status']) : null;
        return [
            'id' => $i->ulid, 'status' => $i->status, 'admin_reason' => $i->admin_reason,
            'handover_reason' => $i->handover_reason, 'handover_text' => $i->handover_reason ? IntakeEngine::reasonText($i->handover_reason) : null,
            'started_by' => $i->started_by,
            'started_by_name' => $i->started_by_user_id ? User::whereKey($i->started_by_user_id)->value('name') : null,
            'pending_question' => $i->pending_question,
            'customer' => ['id' => $i->customer_id, 'name' => $i->customer_name ?: $conversation?->profile_name, 'is_new' => !$i->customer_id],
            'phone' => PhoneNumber::display($i->wa_id), 'conversation_id' => $i->wa_conversation_id,
            'window_open' => (bool) $conversation?->windowOpen(),
            'items' => array_values($i->items ?? []), 'total' => $i->total, 'notes' => $i->notes,
            'salutation' => $i->salutation,
            'address' => $i->address, 'latitude' => $i->latitude, 'longitude' => $i->longitude, 'location_source' => $i->location_source,
            'location_confirmed' => (bool) $i->location_confirmed_at, 'distance_km' => $i->distance_km,
            'out_of_area' => $i->out_of_area, 'area_approved' => (bool) $i->area_approved_at,
            'delivery_date' => $i->delivery_date?->format('Y-m-d'), 'delivery_date_requested' => $i->delivery_date_requested,
            'payment_method' => $i->payment_method, 'payment_url' => $i->payment_url, 'paid_at' => $i->paid_at,
            'has_proof' => (bool) $i->payment_proof_path, 'proof_message_id' => $i->payment_proof_message_id,
            'order' => $order ? ['id' => $order->id, 'order_number' => $order->order_number, 'status' => $order->status] : null,
            'ai' => ['calls' => $i->ai_calls, 'input_tokens' => $i->ai_input_tokens, 'cached_tokens' => $i->ai_cached_tokens,
                     'output_tokens' => $i->ai_output_tokens, 'cost_usd' => round((float) $i->ai_cost_usd, 6)],
            'last_customer_message_at' => $i->last_customer_message_at, 'reminded_at' => $i->reminded_at,
            'created_at' => $i->created_at, 'updated_at' => $i->updated_at, 'closed_at' => $i->closed_at,
        ];
    }
}
