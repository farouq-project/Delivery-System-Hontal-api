<?php

namespace App\Http\Middleware;

use App\Services\FeatureManager;
use Closure;
use Illuminate\Http\Request;

/**
 * Gates a route group behind a per-merchant feature flag (`feature:pos`).
 *
 * Also requires a merchant context: MerchantScope does not filter queries for users
 * with a null merchant_id, so without this check such a user would see every
 * merchant's products and sales.
 */
class EnsureFeatureEnabled
{
    public function __construct(private readonly FeatureManager $features) {}

    public function handle(Request $request, Closure $next, string $feature): mixed
    {
        $merchantId = $request->user()?->merchant_id;

        if (!$merchantId) {
            return response()->json(['message' => 'This feature requires a merchant account.'], 403);
        }

        if (!$this->features->isEnabled($merchantId, $feature)) {
            return response()->json([
                'message' => 'This feature is not enabled for your merchant.',
                'code'    => 'feature_disabled',
            ], 403);
        }

        return $next($request);
    }
}
