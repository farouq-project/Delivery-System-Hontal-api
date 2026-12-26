<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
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
use App\Services\Intake\IntakeScheduler;
use App\Models\WaAccount;
use App\Services\WhatsApp\PhoneNumber;
use App\Services\WhatsApp\UnansweredWatcher;
use App\Services\WhatsApp\WhatsAppClient;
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
        if ($status === 'active') { // chat orders whose order is not finished: the bot still follows them up
            $followUps = WaIntake::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('status', 'completed')
                ->whereNotNull('order_id')->where('completed_at', '>=', now()->subDays(14))->orderByDesc('updated_at')->limit(100)->get();
            $open = DeliveryOrder::withoutGlobalScope(MerchantScope::class)->whereIn('id', $followUps->pluck('order_id'))
                ->whereIn('status', WaIntake::FOLLOWUP_ORDER_STATUSES)->pluck('id')->flip();
            $intakes = $intakes->concat($followUps->filter(fn (WaIntake $i) => isset($open[$i->order_id]) && $i->followup_pause_reason !== 'admin_closed'))
                ->sortByDesc('updated_at')->values();
        }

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
            ->orderBy('id')->limit(200)->get();

        return response()->json(['data' => $this->row($i) + [
            'messages' => $messages->map(fn (WaMessage $m) => self::chatRow($m))->values(),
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
        // The last few messages of each chat (customer, bot, admin and order notifications), newest last; reactions and edits left out
        $recent = WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('wa_conversation_id', $chats->pluck('id'))
            ->where(fn ($q) => $q->where('direction', 'inbound')->orWhereIn('event', ['intake_bot', 'app_reply', 'reply', 'auto_reply', ...TenantWaSetting::EVENTS]))
            ->where(fn ($q) => $q->whereNotIn('type', WaMessage::NON_CONTENT_TYPES)->orWhere('type', 'revoke'))
            ->where('created_at', '>=', now()->subDays(3))->orderByDesc('id')->limit(600)->get()
            ->groupBy('wa_conversation_id')->map(fn ($rows) => $rows->take(3)->reverse()->values());

        return response()->json(['data' => [
            'chats' => $chats->map(fn (WaConversation $c) => [
                'id' => $c->id, 'name' => $customers[$c->customer_id] ?? $c->profile_name, 'is_customer' => (bool) $c->customer_id,
                'phone' => PhoneNumber::display($c->wa_id), 'last_inbound_at' => $c->last_inbound_at, 'window_open' => $c->windowOpen(),
                'last_message' => ($recent[$c->id] ?? collect())->where('direction', 'inbound')->last()?->displayText(),
                'messages' => ($recent[$c->id] ?? collect())->map(fn (WaMessage $m) => self::chatRow($m))->values(),
                // Waiting for a reply since: the unanswered stretch, or the customer's last message (a deleted one does not count)
                'waiting_since' => $c->waitingSince($recent[$c->id] ?? collect()),
                'handled_at' => $c->handled_at,
                'intake' => isset($intakes[$c->id]) ? ['id' => $intakes[$c->id]->ulid, 'status' => $intakes[$c->id]->status] : null,
            ])->values(),
            'enabled' => TenantWaSetting::forMerchant($merchantId)->intakes(),
            'timezone' => UnansweredWatcher::timezone($merchantId),
        ]]);
    }

    /** "Mark handled" in Recent chats: the admin dealt with this chat (any chat role) */
    public function handled(Request $request, WaConversation $conversation): JsonResponse
    {
        abort_unless((int) $conversation->merchant_id === $this->merchantId($request), 404);
        $conversation->markHandled();
        $this->engine->adminHandled($conversation); // a chat order waiting for the admin lets go
        return response()->json(null, 204);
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
        app(IntakeScheduler::class)->nudge($intake); // the first answer, after the natural delay
        return response()->json(['data' => $this->row($intake)], 201);
    }

    public function setPrices(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        // Each price is a number, or {price, name, unit, save_as_product} to name the item and keep it in the catalogue
        $data = $request->validate([
            'prices' => 'required|array|min:1', 'prices.*' => 'required',
            'prices.*.price' => 'sometimes|numeric|min:1|max:100000000', 'prices.*.name' => 'sometimes|nullable|string|max:120',
            'prices.*.unit' => 'sometimes|nullable|string|max:30', 'prices.*.save_as_product' => 'sometimes|boolean',
        ]);
        foreach ($data['prices'] as $entry) {
            $price = is_array($entry) ? ($entry['price'] ?? null) : $entry;
            if (!is_numeric($price) || $price < 1 || $price > 100000000) {
                return response()->json(['message' => 'Every price must be above zero.', 'errors' => ['prices' => ['Every price must be above zero.']]], 422);
            }
        }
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

    /** "Resume bot": any paused state (a chat order with the admin, or the bot paused or quiet after an order) */
    public function resume(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        $resumed = null;
        $response = $this->act(function () use ($i, &$resumed) {
            $resumed = $this->engine->resume($i);
        }, $i);
        if ($response->status() === 200 && $resumed) {
            app(IntakeScheduler::class)->nudge($resumed->fresh()); // reads what is waiting, after the natural delay
        }
        return $response;
    }

    /** "Stop following up": the bot no longer answers about this order */
    public function closeFollowUp(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        return $this->act(fn () => $this->engine->closeFollowUp($i), $i);
    }

    public function cancel(Request $request, string $intake): JsonResponse
    {
        $i = $this->find($request, $intake);
        return $this->act(fn () => $this->engine->cancelByAdmin($i), $i);
    }

    /**
     * A photo or file a customer sent in a chat (thumbnails in Chat orders). Downloaded from
     * WhatsApp the first time and kept privately; a payment proof is already stored.
     */
    public function media(Request $request, WaMessage $message, WhatsAppClient $client): Response
    {
        abort_unless((int) $message->merchant_id === $this->merchantId($request), 404);
        abort_unless($message->direction === 'inbound' && in_array($message->type, WaMessage::MEDIA_TYPES, true), 404);
        $disk = Storage::disk(config('intake.proof_disk', 'local'));
        $proof = WaIntake::withoutGlobalScope(MerchantScope::class)->where('payment_proof_message_id', $message->id)->value('payment_proof_path');
        if ($proof && $disk->exists($proof)) {
            return $disk->response($proof, null, ['Cache-Control' => 'private, max-age=3600']);
        }
        if ($message->media_path && $disk->exists($message->media_path)) {
            return $disk->response($message->media_path, null, ['Cache-Control' => 'private, max-age=3600']); // kept when it arrived
        }
        $stored = collect($disk->files("wa-media/{$message->merchant_id}"))->first(fn ($f) => str_starts_with(basename($f), "{$message->id}."));
        if (!$stored) {
            $mediaId = ($message->payload ?? [])[$message->type]['id'] ?? null;
            $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($message->wa_account_id);
            abort_unless($mediaId && $account, 404, 'No file for this message.');
            try {
                $file = $client->downloadMedia($account, (string) $mediaId);
            } catch (\Throwable $e) {
                abort(404, 'The file is no longer available from WhatsApp.');
            }
            $ext = match (true) {
                str_contains($file['mime'], 'png') => 'png', str_contains($file['mime'], 'pdf') => 'pdf', str_contains($file['mime'], 'webp') => 'webp',
                str_contains($file['mime'], 'mp4') => 'mp4', default => 'jpg',
            };
            $stored = "wa-media/{$message->merchant_id}/{$message->id}.{$ext}";
            $disk->put($stored, $file['body']);
        }
        return $disk->response($stored, null, ['Cache-Control' => 'private, max-age=3600']);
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

    /** A message as Chat orders shows it: readable text, and whether there is a photo or file to open */
    public static function chatRow(WaMessage $m): array
    {
        $location = $m->type === 'location' ? (($m->payload ?? [])['location'] ?? null) : null;
        return [
            'id' => $m->id, 'direction' => $m->direction, 'event' => $m->event, 'type' => $m->type,
            'body' => $m->displayText(), 'status' => $m->status, 'created_at' => $m->created_at, 'deleted' => $m->type === 'revoke',
            'has_media' => $m->direction === 'inbound' && in_array($m->type, WaMessage::MEDIA_TYPES, true),
            'location' => isset($location['latitude'], $location['longitude']) ? ['latitude' => $location['latitude'], 'longitude' => $location['longitude']] : null,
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
            'address' => $i->address, 'address_detail' => $i->address_detail, 'latitude' => $i->latitude, 'longitude' => $i->longitude, 'location_source' => $i->location_source,
            'location_confirmed' => (bool) $i->location_confirmed_at, 'distance_km' => $i->distance_km,
            'out_of_area' => $i->out_of_area, 'area_approved' => (bool) $i->area_approved_at,
            'delivery_date' => $i->delivery_date?->format('Y-m-d'), 'delivery_date_requested' => $i->delivery_date_requested,
            'payment_method' => $i->payment_method, 'payment_url' => $i->payment_url, 'paid_at' => $i->paid_at,
            'has_proof' => (bool) $i->payment_proof_path, 'proof_message_id' => $i->payment_proof_message_id,
            'order' => $order ? ['id' => $order->id, 'order_number' => $order->order_number, 'status' => $order->status] : null,
            // After the order: the bot follows up until it is finished
            'followup' => $i->status === 'completed' && $order ? [
                'mode' => IntakeEngine::followUpMode(DeliveryOrder::withoutGlobalScope(MerchantScope::class)->find($order->id)),
                'paused' => (bool) $i->followup_paused_at, 'pause_reason' => $i->followup_pause_reason,
                'pause_text' => $i->followup_pause_reason ? IntakeEngine::reasonText($i->followup_pause_reason) : null,
                'quiet_until' => $i->followup_quiet_until?->isFuture() ? $i->followup_quiet_until : null,
                'handovers' => (int) $i->followup_handovers, 'max_handovers' => IntakeEngine::FOLLOWUP_MAX_HANDOVERS,
                'ai_calls' => (int) $i->followup_ai_calls, 'ai_cap' => (int) (TenantWaSetting::forMerchant((int) $i->merchant_id)->intake_followup_ai_cap ?? 10),
            ] : null,
            'can_resume' => $i->status === 'handed_over' || ($i->status === 'completed' && $i->followupPaused()),
            // Every state the admin can end: a chat order in progress or with the admin (cancel), or the follow-up after an order (close)
            'can_cancel' => !in_array($i->status, WaIntake::CLOSED, true),
            'can_close_followup' => $i->status === 'completed' && $order && in_array($order->status, WaIntake::FOLLOWUP_ORDER_STATUSES, true)
                && $i->followup_pause_reason !== 'admin_closed',
            'ai' => ['calls' => $i->ai_calls, 'input_tokens' => $i->ai_input_tokens, 'cached_tokens' => $i->ai_cached_tokens,
                     'output_tokens' => $i->ai_output_tokens, 'cost_usd' => round((float) $i->ai_cost_usd, 6)],
            'last_customer_message_at' => $i->last_customer_message_at, 'reminded_at' => $i->reminded_at,
            'created_at' => $i->created_at, 'updated_at' => $i->updated_at, 'closed_at' => $i->closed_at,
        ];
    }
}
