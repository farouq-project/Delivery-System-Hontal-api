<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Scopes\MerchantScope;
use App\Models\WaMarketingConsent;
use App\Models\WaOutreachMessage;
use App\Models\WaOutreachPromo;
use App\Models\WaOutreachSetting;
use App\Services\WhatsApp\Outreach;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Follow-up & promo from the admins' own WhatsApp (see Outreach).
 * Owner: the switch, the texts and the promos (WhatsApp → Follow-up & promo).
 * Owner and staff (ops, dispatcher): what may be sent to a customer, "Open WhatsApp", the customer's answer.
 */
class OutreachController extends Controller
{
    public function __construct(private readonly Outreach $outreach) {}

    // ── Owner ───────────────────────────────────────────────────────────────────────

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->overview($this->merchantId($request))]);
    }

    public function update(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'follow_up_text' => 'sometimes|nullable|string|max:1000',
            'opt_in_text' => 'sometimes|nullable|string|max:1000',
        ]);
        WaOutreachSetting::updateOrCreate(['merchant_id' => $mid], $data + ['updated_by' => $request->user()->id]);
        return response()->json(['data' => $this->overview($mid)]);
    }

    public function savePromo(Request $request, ?int $promo = null): JsonResponse
    {
        $mid = $this->merchantId($request);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'body' => 'required|string|max:1000', 'active' => 'sometimes|boolean',
            'starts_on' => 'nullable|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on',
        ]);
        if ($promo) {
            WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $mid)->findOrFail($promo)->update($data);
        } else {
            WaOutreachPromo::create($data + ['merchant_id' => $mid, 'created_by' => $request->user()->id]);
        }
        return response()->json(['data' => $this->overview($mid)]);
    }

    public function deletePromo(Request $request, int $promo): JsonResponse
    {
        $mid = $this->merchantId($request);
        // Sent promos stay in the log; the promo itself is only switched off
        WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $mid)->findOrFail($promo)->update(['active' => false]);
        return response()->json(['data' => $this->overview($mid)]);
    }

    // ── Owner and staff (CRM) ───────────────────────────────────────────────────────

    public function options(Request $request, int $customer): JsonResponse
    {
        $mid = $this->merchantId($request);
        return response()->json(['data' => $this->outreach->options($mid, $this->customer($mid, $customer))]);
    }

    public function open(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        $data = $request->validate([
            'customer_id' => 'required|integer', 'kind' => ['required', Rule::in(Outreach::KINDS)], 'promo_id' => 'nullable|integer',
        ]);
        $customer = $this->customer($mid, (int) $data['customer_id']); // another merchant's customer: 404
        try {
            $opened = $this->outreach->open($mid, $customer, $data['kind'], $data['promo_id'] ?? null, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $opened], 201);
    }

    public function consent(Request $request, int $customer): JsonResponse
    {
        $mid = $this->merchantId($request);
        $data = $request->validate(['status' => ['nullable', Rule::in(['yes', 'no'])], 'note' => 'nullable|string|max:191']);
        $found = $this->customer($mid, $customer);
        try {
            $this->outreach->setConsent($mid, $found, $data['status'] ?? null, $request->user(), $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['data' => $this->outreach->options($mid, $this->customer($mid, $customer))]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────

    private function overview(int $mid): array
    {
        $s = WaOutreachSetting::for($mid);
        $month = now()->subDays(Outreach::INTERVAL_DAYS);
        $log = fn () => WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $mid)->where('opened_at', '>=', $month);
        $consents = WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $mid)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        return [
            'settings' => ['enabled' => $s->enabled, 'follow_up_text' => $s->follow_up_text, 'opt_in_text' => $s->opt_in_text],
            'defaults' => ['follow_up_text' => Outreach::DEFAULT_FOLLOW_UP, 'opt_in_text' => Outreach::DEFAULT_OPT_IN],
            'rules' => ['interval_days' => Outreach::INTERVAL_DAYS, 'window' => ['start' => Outreach::WINDOW_START, 'end' => Outreach::WINDOW_END]],
            'promos' => WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $mid)->orderByDesc('active')->orderByDesc('id')->get()
                ->map(fn ($p) => $p->only(['id', 'name', 'body', 'active', 'starts_on', 'ends_on']) + [
                    'sent' => WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('promo_id', $p->id)->count(),
                    'confirmed' => WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('promo_id', $p->id)->whereNotNull('confirmed_at')->count(),
                ]),
            'last_30_days' => [
                'follow_up' => $log()->where('kind', 'follow_up')->count(), 'promo' => $log()->where('kind', 'promo')->count(),
                'opt_in' => $log()->where('kind', 'opt_in')->count(), 'confirmed' => $log()->whereNotNull('confirmed_at')->count(),
            ],
            'consents' => ['yes' => (int) ($consents['yes'] ?? 0), 'no' => (int) ($consents['no'] ?? 0)],
        ];
    }

    private function customer(int $mid, int $id): Customer
    {
        return Customer::withoutGlobalScopes()->where('merchant_id', $mid)->findOrFail($id);
    }

    private function merchantId(Request $request): int
    {
        $user = $request->user();
        $mid = in_array($user->role, ['super_admin', 'developer'], true) && $request->has('merchant_id') ? (int) $request->input('merchant_id') : (int) $user->merchant_id;
        abort_unless($mid > 0, 403, 'No merchant context.');
        // Staff send only where the owner switched it on (the owner's own page works either way)
        abort_if(in_array($user->role, ['dispatcher', 'merchant_ops'], true) && !WaOutreachSetting::for($mid)->enabled, 403, Outreach::reasonText('off'));
        return $mid;
    }
}
