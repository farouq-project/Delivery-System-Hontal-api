<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\GoogleApiUsageLog;
use App\Models\Merchant;
use App\Models\HontalKirimCredit;
use App\Models\MerchantFeature;
use App\Models\MerchantSubscription;
use App\Models\PlatformPlan;
use App\Models\User;
use App\Services\MerchantActivityService;
use App\Services\MerchantProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MerchantController extends Controller
{
    public function __construct(
        private readonly MerchantProvisioningService $provisioningService
    ) {}

    public function growthTargets(): JsonResponse
    {
        $merchants = Merchant::query()
            ->select('merchants.id', 'merchants.company_name', 'merchants.email')
            ->with(['subscription.plan:id,name,slug'])
            ->orderBy('merchants.company_name')
            ->get()
            ->map(fn($m) => [
                'id'           => $m->id,
                'company_name' => $m->company_name,
                'email'        => $m->email,
                'city'         => null,
                'plan_name'    => $m->subscription?->plan?->name,
                'plan_slug'    => $m->subscription?->plan?->slug,
                'sub_status'   => $m->subscription?->status,
            ])
            ->values();

        return response()->json(['data' => $merchants]);
    }

    public function index(Request $request)
    {
        $query = Merchant::query()
            ->select('merchants.*')
            ->with(['subscription.plan:id,name,slug,monthly_price'])
            ->withCount('branches')
            ->with(['users' => fn($q) => $q->where('role', 'merchant_owner')
                ->select('id', 'merchant_id', 'name', 'email', 'last_login_at')
                ->limit(1)])
            ->withCount([
                'orders as monthly_deliveries' => fn($q) => $q
                    ->where('status', 'delivered')
                    ->whereMonth('created_at', now()->month)
                    ->whereYear('created_at', now()->year),
            ])
            ->withSum(['orders as monthly_revenue' => fn($q) => $q
                ->where('status', 'delivered')
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year),
            ], 'order_value')
            ->when($request->search, fn($q, $s) => $q->where(function ($q) use ($s) {
                $q->where('merchants.company_name', 'like', "%{$s}%")
                  ->orWhere('merchants.email', 'like', "%{$s}%")
                  ->orWhere('merchants.phone', 'like', "%{$s}%")
                  ->orWhere('merchants.id', is_numeric($s) ? (int) $s : -1)
                  ->orWhereHas('users', fn($u) => $u
                      ->where('role', 'merchant_owner')
                      ->where(fn($u) => $u
                          ->where('name', 'like', "%{$s}%")
                          ->orWhere('email', 'like', "%{$s}%")
                      )
                  );
            }))
            ->when($request->subscription_status, fn($q, $st) =>
                $q->whereHas('subscription', fn($q) => $q->where('status', $st))
            )
            ->when($request->plan, fn($q, $pl) =>
                $q->whereHas('subscription.plan', fn($q) => $q->where('slug', $pl))
            )
            ->when($request->merchant_type,
                fn($q, $t) => $q->where('merchants.merchant_type', $t),
                // By default: Sistem Merchants page — exclude internal and kirim
                fn($q) => $q->where(fn($q) => $q
                    ->whereNotIn('merchants.merchant_type', ['kirim', 'internal'])
                    ->orWhereNull('merchants.merchant_type')
                )
            );

        $sort = $request->sort ?? 'created';
        match ($sort) {
            'name'       => $query->orderBy('merchants.company_name'),
            'revenue'    => $query->orderByDesc('monthly_revenue'),
            'deliveries' => $query->orderByDesc('monthly_deliveries'),
            default      => $query->orderByDesc('merchants.created_at'),
        };

        $merchants = $query->paginate($request->per_page ?? 20);

        $merchants->through(fn($m) => [
            'id'                 => $m->id,
            'company_name'       => $m->company_name,
            'email'              => $m->email,
            'created_at'         => $m->created_at,
            'owner'              => $m->users->first() ? [
                'name'          => $m->users->first()->name,
                'email'         => $m->users->first()->email,
                'last_login_at' => $m->users->first()->last_login_at,
            ] : null,
            'subscription'       => $m->subscription ? [
                'id'            => $m->subscription->id,
                'status'        => $m->subscription->status,
                'plan_name'     => $m->subscription->plan?->name,
                'plan_slug'     => $m->subscription->plan?->slug,
                'trial_ends_at' => $m->subscription->trial_ends_at?->toDateString(),
                'expires_at'    => $m->subscription->expires_at?->toDateString(),
            ] : null,
            'branches_count'     => $m->branches_count,
            'monthly_deliveries' => $m->monthly_deliveries ?? 0,
            'monthly_revenue'    => $m->monthly_revenue ?? 0,
        ]);

        return response()->json($merchants);
    }

    public function show(Merchant $merchant)
    {
        $merchant->load([
            'subscription.plan',
            'users:id,merchant_id,name,email,role,is_active,last_login_at',
            'branches:id,merchant_id,name,address,is_active',
            'settings',
            'features:id,merchant_id,feature,is_enabled',
            'billing',
        ]);

        $deliverySummary = DB::table('delivery_orders')
            ->where('merchant_id', $merchant->id)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $monthlyRevenue = DB::table('delivery_orders')
            ->where('merchant_id', $merchant->id)
            ->where('status', 'delivered')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('order_value');

        return response()->json([
            'data' => [
                'merchant'         => $merchant,
                'delivery_summary' => $deliverySummary,
                'monthly_revenue'  => $monthlyRevenue,
            ],
        ]);
    }

    public function updateStatus(Request $request, Merchant $merchant)
    {
        $data = $request->validate([
            'status' => ['required', 'in:' . implode(',', MerchantSubscription::STATUSES)],
        ]);

        try {
            $subscription = $this->provisioningService->updateSubscriptionStatus($merchant, $data['status']);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => "Merchant status updated to {$data['status']}.",
            'data'    => $subscription->load('plan:id,name,slug'),
        ]);
    }

    public function users(Merchant $merchant)
    {
        $users = $merchant->users()
            ->select('id', 'ulid', 'name', 'email', 'role', 'is_active', 'last_login_at')
            ->orderBy('role')
            ->orderBy('name')
            ->paginate(25);

        return response()->json($users);
    }

    public function deliverySummary(Merchant $merchant)
    {
        $byStatus = DB::table('delivery_orders')
            ->where('merchant_id', $merchant->id)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->get();

        $byMonth = DB::table('delivery_orders')
            ->where('merchant_id', $merchant->id)
            ->where('status', 'delivered')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, COUNT(*) as deliveries, SUM(order_value) as revenue")
            ->groupByRaw("DATE_FORMAT(created_at, '%Y-%m')")
            ->orderByDesc('month')
            ->limit(12)
            ->get();

        return response()->json(['data' => compact('byStatus', 'byMonth')]);
    }

    public function features(Merchant $merchant)
    {
        $available = PlatformPlan::AVAILABLE_FEATURES;
        $enabled   = $merchant->features()->pluck('is_enabled', 'feature')->toArray();

        $features = collect($available)->map(fn($label, $key) => [
            'key'        => $key,
            'label'      => $label,
            'is_enabled' => (bool) ($enabled[$key] ?? false),
        ])->values();

        return response()->json(['data' => $features]);
    }

    public function updateFeature(Request $request, Merchant $merchant, string $featureKey)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);

        if (!array_key_exists($featureKey, PlatformPlan::AVAILABLE_FEATURES)) {
            return response()->json(['message' => 'Invalid feature key.'], 422);
        }

        $feature = $merchant->features()->firstOrCreate(
            ['feature' => $featureKey],
            ['is_enabled' => false]
        );
        $feature->update(['is_enabled' => $data['enabled']]);
        \Illuminate\Support\Facades\Cache::forget("feature:{$merchant->id}:{$featureKey}"); // takes effect now, not after the cache expires

        MerchantActivityService::log(
            $merchant->id,
            'feature_updated',
            sprintf(
                '%s feature "%s"',
                $data['enabled'] ? 'Enabled' : 'Disabled',
                PlatformPlan::AVAILABLE_FEATURES[$featureKey]
            ),
            ['feature' => $featureKey, 'enabled' => $data['enabled']],
            $request->user()->id
        );

        return response()->json(['data' => $feature, 'message' => 'Feature updated.']);
    }

    public function usage(Merchant $merchant)
    {
        $sub  = $merchant->subscription;
        $plan = $sub?->plan;

        $deliveries = DB::table('delivery_orders')
            ->where('merchant_id', $merchant->id)
            ->where('status', 'delivered')
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();

        $drivers = DB::table('drivers')
            ->where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->count();

        $branches = DB::table('merchant_branches')
            ->where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->count();

        $customers = DB::table('customers')
            ->where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->count();

        return response()->json([
            'data' => [
                'plan'        => $plan ? ['name' => $plan->name, 'slug' => $plan->slug] : null,
                'subscription_status' => $sub?->status,
                'deliveries'  => ['used' => $deliveries,  'limit' => $plan?->delivery_limit],
                'drivers'     => ['used' => $drivers,     'limit' => $plan?->driver_limit],
                'branches'    => ['used' => $branches,    'limit' => $plan?->branch_limit],
                'customers'   => ['used' => $customers,   'limit' => $plan?->customer_limit],
            ],
        ]);
    }

    public function activity(Request $request, Merchant $merchant)
    {
        $log = $merchant->activityLog()
            ->with('actor:id,name,email')
            ->when($request->event_type, fn($q, $t) => $q->where('event_type', $t))
            ->paginate($request->per_page ?? 25);

        return response()->json($log);
    }

    public function resetUserPassword(Request $request, Merchant $merchant, User $user)
    {
        abort_unless($user->merchant_id === $merchant->id, 403, 'User does not belong to this merchant.');

        $newPassword = Str::password(10, symbols: false);
        $user->update(['password' => Hash::make($newPassword)]);

        MerchantActivityService::log(
            $merchant->id,
            'user_password_reset',
            "Password reset for user {$user->name} ({$user->email})",
            ['user_id' => $user->id],
            $request->user()->id
        );

        return response()->json(['message' => 'Password reset.', 'temp_password' => $newPassword]);
    }

    public function deactivateUser(Request $request, Merchant $merchant, User $user)
    {
        abort_unless($user->merchant_id === $merchant->id, 403, 'User does not belong to this merchant.');

        $user->update(['is_active' => false]);

        MerchantActivityService::log(
            $merchant->id,
            'user_deactivated',
            "User {$user->name} ({$user->email}) deactivated",
            ['user_id' => $user->id],
            $request->user()->id
        );

        return response()->json(['message' => 'User deactivated.']);
    }

    public function reactivateUser(Request $request, Merchant $merchant, User $user)
    {
        abort_unless($user->merchant_id === $merchant->id, 403, 'User does not belong to this merchant.');

        $user->update(['is_active' => true]);

        MerchantActivityService::log(
            $merchant->id,
            'user_reactivated',
            "User {$user->name} ({$user->email}) reactivated",
            ['user_id' => $user->id],
            $request->user()->id
        );

        return response()->json(['message' => 'User reactivated.']);
    }

    public function deleteUser(Request $request, Merchant $merchant, User $user)
    {
        abort_unless($user->merchant_id === $merchant->id, 403, 'User does not belong to this merchant.');

        if ($user->role === 'merchant_owner') {
            return response()->json(['message' => 'Cannot delete the merchant owner account.'], 422);
        }

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Cannot delete your own account.'], 422);
        }

        // Determine whether historical records exist (drivers with completed deliveries)
        $hasHistory = false;
        if ($user->role === 'driver') {
            $driver = Driver::where('user_id', $user->id)->first();
            if ($driver) {
                $hasHistory = DeliveryOrder::withoutGlobalScopes()
                    ->where('driver_id', $driver->id)
                    ->whereIn('status', ['in_transit', 'delivered', 'failed'])
                    ->exists();
            }
        }

        $method = $hasHistory ? 'soft_delete' : 'hard_delete';

        MerchantActivityService::log(
            $merchant->id,
            'user_deleted',
            "User {$user->name} ({$user->role}) permanently removed",
            ['user_id' => $user->id, 'role' => $user->role, 'email' => $user->email, 'method' => $method],
            $request->user()->id
        );

        if ($hasHistory) {
            // Soft delete preserves audit trail referential integrity
            $user->delete();
        } else {
            $user->forceDelete();
        }

        return response()->json(['data' => ['deleted' => true, 'method' => $method]]);
    }

    // ─── Part 7: Support Console ──────────────────────────────────────────────

    public function supportConsole(Merchant $merchant): JsonResponse
    {
        $now = now();

        $recentActivity = $merchant->activityLog()
            ->with('actor:id,name')
            ->limit(10)
            ->get()
            ->map(fn($e) => [
                'id'         => $e->id,
                'event_type' => $e->event_type,
                'description'=> $e->description,
                'actor_name' => $e->actor?->name,
                'created_at' => $e->created_at,
            ]);

        $apiUsage = DB::table('google_api_usage_logs')
            ->where('merchant_id', $merchant->id)
            ->whereMonth('created_at', $now->month)
            ->whereYear('created_at', $now->year)
            ->selectRaw('COUNT(*) as requests, SUM(estimated_units) as units, SUM(CASE WHEN cache_hit = 1 THEN 1 ELSE 0 END) as cache_hits')
            ->first();

        $cacheHitRate = ($apiUsage->requests ?? 0) > 0
            ? round(($apiUsage->cache_hits / $apiUsage->requests) * 100, 1)
            : 0;

        return response()->json([
            'data' => [
                'support_notes'   => $merchant->support_notes,
                'internal_notes'  => $merchant->internal_notes,
                'recent_activity' => $recentActivity,
                'api_usage_summary' => [
                    'requests_this_month'        => (int) ($apiUsage->requests ?? 0),
                    'estimated_units_this_month'  => (int) ($apiUsage->units ?? 0),
                    'cache_hit_rate'             => $cacheHitRate,
                ],
            ],
        ]);
    }

    public function updateSupportNotes(Request $request, Merchant $merchant): JsonResponse
    {
        $data = $request->validate([
            'support_notes'  => 'nullable|string|max:5000',
            'internal_notes' => 'nullable|string|max:5000',
        ]);

        $merchant->update($data);

        MerchantActivityService::log(
            $merchant->id,
            'support_notes_updated',
            'Support console notes updated',
            [],
            $request->user()->id
        );

        return response()->json(['message' => 'Notes saved.']);
    }

    public function convertToKirim(Request $request, Merchant $merchant): JsonResponse
    {
        if (in_array($merchant->merchant_type, ['internal', 'kirim'])) {
            return response()->json(['message' => 'Merchant is already ' . $merchant->merchant_type . '.'], 422);
        }

        DB::transaction(function () use ($merchant) {
            $merchant->update(['merchant_type' => 'kirim']);

            MerchantFeature::updateOrCreate(
                ['merchant_id' => $merchant->id, 'feature' => 'hontal_kirim'],
                ['is_enabled' => true]
            );

            HontalKirimCredit::firstOrCreate(
                ['merchant_id' => $merchant->id],
                ['balance_idr' => 0, 'low_balance_threshold_idr' => 100_000]
            );
        });

        return response()->json(['message' => 'Merchant converted to Kirim.', 'data' => $merchant->fresh()]);
    }
}
