<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\CustomerHabitService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Merchant CRM — customer buying habits (read-only).
 */
class CrmController extends Controller
{
    private const CACHE_SECONDS = 600;

    public function __construct(private readonly CustomerHabitService $habits) {}

    public function customerHabits(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        if (!$mid) {
            return response()->json(['message' => 'No merchant context.'], 403);
        }

        $tz    = Merchant::find($mid)?->timezone ?? config('app.timezone', 'Asia/Jakarta');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $key   = "crm:customer-habits:{$mid}:{$today->toDateString()}";

        if ($request->boolean('refresh')) {
            Cache::forget($key);
        }

        $data = Cache::remember($key, self::CACHE_SECONDS, fn() => $this->habits->forMerchant($mid, $today));

        return response()->json(['data' => $data]);
    }

    /** Same rule as Business Intelligence: super_admin / developer may pick a merchant. */
    private function merchantId(Request $request): ?int
    {
        $user = $request->user();
        if (in_array($user->role, ['super_admin', 'developer']) && $request->has('merchant_id')) {
            return (int) $request->query('merchant_id');
        }
        return $user->merchant_id ? (int) $user->merchant_id : null;
    }
}
