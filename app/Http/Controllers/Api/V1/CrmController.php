<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\CrmFollowUpService;
use App\Services\CustomerHabitService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Merchant CRM — customer buying habits, and the "Follow up today" list built on them.
 */
class CrmController extends Controller
{
    private const CACHE_SECONDS = 600;

    public function __construct(
        private readonly CustomerHabitService $habits,
        private readonly CrmFollowUpService $followUps,
    ) {}

    public function customerHabits(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        if (!$mid) {
            return response()->json(['message' => 'No merchant context.'], 403);
        }
        [, $data] = $this->habitsToday($mid, $request->boolean('refresh'));

        return response()->json(['data' => $data]);
    }

    /** "Follow up today": due and overdue customers, with who ticked them off today */
    public function followUps(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        if (!$mid) {
            return response()->json(['message' => 'No merchant context.'], 403);
        }
        $limit = $request->validate(['limit' => 'nullable|integer|min:1|max:2000'])['limit'] ?? CrmFollowUpService::DAILY_CAP;
        [$today, $habits] = $this->habitsToday($mid, $request->boolean('refresh'));

        return response()->json(['data' => $this->followUps->today($mid, $today, $habits, (int) $limit)]);
    }

    /** Tick customers "OK" (followed up today), or untick them; "check all" sends every id on the list */
    public function markFollowUps(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        if (!$mid) {
            return response()->json(['message' => 'No merchant context.'], 403);
        }
        $data = $request->validate([
            'customer_ids'   => 'required|array|min:1|max:2000',
            'customer_ids.*' => 'integer',
            'done'           => 'required|boolean',
            'limit'          => 'nullable|integer|min:1|max:2000', // the list shown, to answer with
        ]);
        [$today, $habits] = $this->habitsToday($mid);
        $this->followUps->mark($mid, $today, $habits, $data['customer_ids'], (bool) $data['done'], $request->user());

        return response()->json(['data' => $this->followUps->today($mid, $today, $habits, (int) ($data['limit'] ?? CrmFollowUpService::DAILY_CAP))]);
    }

    /** Today's habits in the merchant's time zone, cached for a few minutes (plain arrays only) */
    private function habitsToday(int $mid, bool $refresh = false): array
    {
        $tz    = Merchant::find($mid)?->timezone ?? config('app.timezone', 'Asia/Jakarta');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $key   = "crm:customer-habits:{$mid}:{$today->toDateString()}";

        if ($refresh) {
            Cache::forget($key);
        }

        return [$today, Cache::remember($key, self::CACHE_SECONDS, fn() => $this->habits->forMerchant($mid, $today))];
    }

    /**
     * Same rule as Business Intelligence: super_admin / developer may pick a merchant. A dispatcher
     * uses CRM only where the owner switched follow-up & promo on (to send them from the list).
     */
    private function merchantId(Request $request): ?int
    {
        $user = $request->user();
        if (in_array($user->role, ['super_admin', 'developer']) && $request->has('merchant_id')) {
            return (int) $request->query('merchant_id');
        }
        if ($user->role === 'dispatcher' && (!$user->merchant_id || !\App\Models\WaOutreachSetting::for((int) $user->merchant_id)->enabled)) {
            abort(403, 'Not available for your role.');
        }
        return $user->merchant_id ? (int) $user->merchant_id : null;
    }
}
