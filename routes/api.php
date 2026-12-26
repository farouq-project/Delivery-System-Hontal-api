<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BusinessIntelligenceController;
use App\Http\Controllers\Api\V1\GrowthDashboardController;
use App\Http\Controllers\Api\V1\MarketingCampaignController;
use App\Http\Controllers\Api\V1\GoalController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerDomainController;
use App\Http\Controllers\Api\V1\ExecutiveDashboardController;
use App\Http\Controllers\Api\V1\FeaturesController;
use App\Http\Controllers\Api\V1\MerchantPlatformController;
use App\Http\Controllers\Api\V1\DriverAppController;
use App\Http\Controllers\Api\V1\DriverController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\CrmController;
use App\Http\Controllers\Api\V1\MerchantBillingController;
use App\Http\Controllers\Api\V1\OrderFulfilmentController;
use App\Http\Controllers\Api\V1\WhatsAppSettingsController;
use App\Http\Controllers\Api\V1\AlertsController;
use App\Http\Controllers\Api\Webhooks\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\RoadPathController;
use App\Http\Controllers\Api\V1\RouteController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\Admin\ApplicationController;
use App\Http\Controllers\Api\V1\Admin\BillingController;
use App\Http\Controllers\Api\V1\Admin\AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\CrmMessageTemplateController;
use App\Http\Controllers\Api\V1\Admin\CrmProspectController;
use App\Http\Controllers\Api\V1\Admin\MerchantController as AdminMerchantController;
use App\Http\Controllers\Api\V1\Admin\PlanController;
use App\Http\Controllers\Api\V1\Admin\PlatformDashboardController;
use App\Http\Controllers\Api\V1\Admin\PlatformSettingsController;
use App\Http\Controllers\Api\V1\Admin\SubscriptionController;
use App\Http\Controllers\Api\V1\Admin\CreditPackController;
use App\Http\Controllers\Api\V1\Admin\KirimAdminController;
use App\Http\Controllers\Api\V1\Admin\TrialMerchantController;
use App\Http\Controllers\Api\V1\MerchantSubscriptionController;
use App\Http\Controllers\Api\Public\PublicController;
use App\Http\Controllers\Api\V1\TrackingController;
use App\Http\Controllers\Api\V1\Kirim\DepotController;
use App\Http\Controllers\Api\V1\Kirim\KirimOrderController;
use App\Http\Controllers\Api\V1\Kirim\KirimDispatchController;
use App\Http\Controllers\Api\V1\Kirim\KirimCreditController;
use App\Http\Controllers\Api\V1\Inventory\ProductController as InventoryProductController;
use App\Http\Controllers\Api\V1\Inventory\StockController;
use App\Http\Controllers\Api\V1\Pos\PosController;
use App\Http\Controllers\Api\V1\WhatsAppIntakeController;
use App\Http\Controllers\Api\Webhooks\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

// ─── WEBHOOKS (no auth; verified by signature) ────────────────────────────────
Route::prefix('webhooks')->middleware('throttle:600,1')->group(function () {
    Route::get('whatsapp',  [WhatsAppWebhookController::class, 'verify']);
    Route::post('whatsapp', [WhatsAppWebhookController::class, 'receive']);
    Route::post('payments/midtrans', [PaymentWebhookController::class, 'midtrans']);
});

// ─── PUBLIC ROUTES (no auth) ──────────────────────────────────────────────────
Route::prefix('public')->group(function () {
    Route::post('register-interest', [PublicController::class, 'registerInterest']);
    Route::get('plans',              [PublicController::class, 'plans']);
    Route::get('features',           [PublicController::class, 'features']);
    Route::get('faq',                [PublicController::class, 'faq']);
    Route::get('testimonials',       [PublicController::class, 'testimonials']);
});

Route::prefix('v1')->group(function () {

    // ─── PUBLIC TRACKING (no auth) ────────────────────────────────────
    Route::middleware('throttle:60,1')->get('track/{token}', [TrackingController::class, 'show']);
    Route::middleware('throttle:120,1')->get('track/{token}/meta', [TrackingController::class, 'meta']); // link previews
    // A merchant's published business page (app.hontal.id/toko/{slug})
    Route::middleware('throttle:120,1')->get('public/business-pages/{slug}', [\App\Http\Controllers\Api\V1\BusinessPageController::class, 'publicShow'])->where('slug', '[A-Za-z0-9-]{1,60}');

    // ─── UNAUTHENTICATED UTILITIES ───────────────────────────────────
    Route::middleware('throttle:30,1')->get('utils/parse-maps-link', function (\Illuminate\Http\Request $request) {
        $url = $request->query('url', '');
        if (!$url) {
            return response()->json(['error' => 'url query parameter is required'], 422);
        }
        // Extract lat/lng from common Google Maps URL patterns
        $patterns = [
            '/@(-?\d+\.\d+),(-?\d+\.\d+)/',             // @lat,lng
            '/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/',        // ?q=lat,lng
            '/[?&]query=(-?\d+\.\d+),(-?\d+\.\d+)/',    // ?query=lat,lng
            '/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/',       // ?ll=lat,lng
            '/^(-?\d+\.\d+),\s*(-?\d+\.\d+)$/',         // bare "lat, lng"
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $m)) {
                return response()->json(['lat' => (float) $m[1], 'lng' => (float) $m[2]]);
            }
        }
        return response()->json(['error' => 'Could not extract coordinates from this URL'], 422);
    });

    // ─── AUTH ─────────────────────────────────────────────────────────
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout',          [AuthController::class, 'logout']);
            Route::get('me',               [AuthController::class, 'me']);
            Route::patch('me',             [AuthController::class, 'update']);
            Route::post('change-password', [AuthController::class, 'changePassword'])->middleware('throttle:6,1'); // guessing the current password is slowed down
        });
    });

    // ─── DISPATCHER / OWNER ROUTES ────────────────────────────────────
    // kasir and developer are included so they can access operational endpoints.
    // Fine-grained role checks (owner-only actions) are enforced inside each controller.
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,dispatcher,kasir,developer,merchant_ops'])->group(function () {

        // Feature flags for current merchant
        Route::get('features', [FeaturesController::class, 'index']);

        // Executive Dashboard (Phase 2B — role-gated inside controller)
        Route::get('dashboard/executive', [ExecutiveDashboardController::class, 'index']);

        // Geocoding utility
        Route::post('geocode/address', [OrderController::class, 'geocode']);

        // Customers
        Route::get('customers/search',                [CustomerController::class, 'search']);
        Route::get('customers/template',              [CustomerController::class, 'downloadTemplate']);
        Route::post('customers/bulk-delete',          [CustomerController::class, 'bulkDelete']);
        Route::post('customers/bulk-update-cluster',  [CustomerController::class, 'bulkUpdateCluster']);
        Route::post('customers/deduplicate',          [CustomerController::class, 'deduplicate']);
        Route::post('customers/import',               [CustomerController::class, 'import']);
        Route::post('customers/resolve-maps-link',    [CustomerController::class, 'resolveMapsLink']);
        Route::apiResource('customers', CustomerController::class);

        // Drivers
        Route::get('drivers/live',                     [DriverController::class, 'live']);
        Route::get('drivers/{driver}/location-history',[DriverController::class, 'locationHistory']);
        Route::patch('drivers/{driver}/status',        [DriverController::class, 'updateStatus']);
        Route::apiResource('drivers', DriverController::class);

        // Orders
        Route::get('orders/product-suggestions', [OrderController::class, 'productSuggestions']);
        Route::get('orders/klotters',            [OrderController::class, 'klotters']);
        Route::post('orders/bulk-assign',          [OrderController::class, 'bulkAssign']);
        Route::post('orders/bulk-delete',          [OrderController::class, 'bulkDelete']);
        Route::post('orders/bulk-unassign',        [OrderController::class, 'bulkUnassign']);
        Route::post('orders/bulk-update-cashier',  [OrderController::class, 'bulkUpdateCashier']);
        Route::post('orders/bulk-status',          [OrderController::class, 'bulkUpdateStatus']);
        Route::get('orders/{order}/whatsapp-messages', [WhatsAppSettingsController::class, 'orderMessages']);

        // Admin alerts: the dashboard bell and this user's devices for web push
        Route::get('alerts',                  [AlertsController::class, 'index']);
        Route::post('alerts/read',            [AlertsController::class, 'markRead']);
        Route::get('push/key',                [AlertsController::class, 'pushKey']);
        Route::post('push/subscriptions',     [AlertsController::class, 'subscribe']);
        Route::delete('push/subscriptions',   [AlertsController::class, 'unsubscribe']);
        Route::post('push/test',              [AlertsController::class, 'testPush']);
        Route::post('orders/{order}/assign',  [OrderController::class, 'assign']);
        Route::post('orders/{order}/unassign', [OrderController::class, 'unassign']);
        Route::post('orders/{order}/status',  [OrderController::class, 'updateStatus']);
        Route::get('orders/{order}/history',  [OrderController::class, 'history']);
        Route::get('orders/{order}/fulfilment',   [OrderFulfilmentController::class, 'show']);
        Route::patch('orders/{order}/fulfilment', [OrderFulfilmentController::class, 'update']);
        Route::apiResource('orders', OrderController::class);

        // Reports
        Route::get('reports/cashier-summary', [ReportController::class, 'cashierSummary']);
        Route::get('reports/product-summary', [ReportController::class, 'productSummary']);

        // Routes
        Route::post('routes/generate',               [RouteController::class, 'generate']);
        Route::post('routes/assign-order',           [RouteController::class, 'assignOrder']);
        Route::post('routes/assign-orders',          [RouteController::class, 'assignOrders']);
        Route::post('routes/{route}/lock',           [RouteController::class, 'lock']);
        Route::post('routes/{route}/unlock',         [RouteController::class, 'unlock']);
        Route::post('routes/{route}/reset',            [RouteController::class, 'reset']);
        Route::post('routes/{route}/reset-unassigned', [RouteController::class, 'resetUnassigned']);
        Route::post('routes/{route}/reoptimize',     [RouteController::class, 'reoptimize']);
        Route::patch('routes/{route}/stops/{stop}',  [RouteController::class, 'updateStop']);
        Route::post('routes/{route}/assignments/{assignment}/reorder', [RouteController::class, 'reorderStops']);
        Route::post('routes/{route}/assignments/{assignment}/optimise', [RouteController::class, 'optimiseAssignment']);
        Route::post('routes/{route}/sequence-changes/{change}/undo', [RouteController::class, 'undoSequenceChange'])->whereNumber('change');
        Route::post('routes/road-paths', RoadPathController::class)->middleware('throttle:30,1');
        Route::delete('routes/{route}/stops/{stop}', [RouteController::class, 'removeStop']);
        Route::apiResource('routes', RouteController::class)->except(['store']);

        // Settings
        Route::get('settings',   [SettingsController::class, 'show']);
        Route::patch('settings', [SettingsController::class, 'update']);

        // Cashier names (per-merchant, owner-only write)
        Route::get('settings/cashiers',         [SettingsController::class, 'indexCashiers']);
        Route::post('settings/cashiers',        [SettingsController::class, 'storeCashier']);
        Route::delete('settings/cashiers/{id}', [SettingsController::class, 'destroyCashier']);

        // Cluster names (per-merchant, owner-only write)
        Route::get('settings/clusters',         [SettingsController::class, 'indexClusters']);
        Route::post('settings/clusters',        [SettingsController::class, 'storeCluster']);
        Route::delete('settings/clusters/{id}', [SettingsController::class, 'destroyCluster']);

        // Payment methods (read-only for all authenticated roles — used in order creation)
        Route::get('settings/payment-methods', [SettingsController::class, 'indexPaymentMethods']);

        // Subscription (merchant-facing — own plan & credit status)
        Route::get('subscription', [MerchantSubscriptionController::class, 'show']);

        // ─── Merchant Platform (Phase 3 — role-gated inside controller) ─
        Route::prefix('settings/platform')->middleware('block_viewing_writes')->group(function () {
            // Business Profile (company identity — from merchants table)
            Route::get('profile',  [MerchantPlatformController::class, 'getProfile']);
            Route::patch('profile', [MerchantPlatformController::class, 'updateProfile']);

            // Business Identity (industry config — from merchant_settings, Phase 6.2)
            Route::get('business',  [MerchantPlatformController::class, 'getBusinessProfile']);
            Route::patch('business', [MerchantPlatformController::class, 'updateBusinessProfile']);

            // Operational
            Route::get('operational',  [MerchantPlatformController::class, 'getOperational']);
            Route::patch('operational', [MerchantPlatformController::class, 'updateOperational']);

            // Business Hours
            Route::get('hours',  [MerchantPlatformController::class, 'getHours']);
            Route::patch('hours', [MerchantPlatformController::class, 'updateHours']);

            // Invoice
            Route::get('invoice',  [MerchantPlatformController::class, 'getInvoice']);
            Route::patch('invoice', [MerchantPlatformController::class, 'updateInvoice']);

            // Tracking
            Route::get('tracking',  [MerchantPlatformController::class, 'getTracking']);
            Route::patch('tracking', [MerchantPlatformController::class, 'updateTracking']);

            // Notifications
            Route::get('notifications',  [MerchantPlatformController::class, 'getNotifications']);
            Route::patch('notifications', [MerchantPlatformController::class, 'updateNotifications']);

            // Payment Methods
            Route::get('payment-methods',            [MerchantPlatformController::class, 'indexPaymentMethods']);
            Route::post('payment-methods',           [MerchantPlatformController::class, 'storePaymentMethod']);
            Route::patch('payment-methods/reorder',  [MerchantPlatformController::class, 'reorderPaymentMethods']);
            Route::patch('payment-methods/{id}',     [MerchantPlatformController::class, 'updatePaymentMethod']);

            // Branches
            Route::get('branches',         [MerchantPlatformController::class, 'indexBranches']);
            Route::post('branches',        [MerchantPlatformController::class, 'storeBranch']);
            Route::patch('branches/{id}',  [MerchantPlatformController::class, 'updateBranch']);
            Route::delete('branches/{id}', [MerchantPlatformController::class, 'destroyBranch']);
        });
    });

    // ─── CUSTOMER DOMAIN (Phase 2A — feature-gated per merchant) ────
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,dispatcher,kasir,developer,merchant_ops'])
        ->prefix('customer-domain')
        ->group(function () {
            // Per-customer: profile, timeline, metrics
            Route::get('customers/{customerId}/profile',         [CustomerDomainController::class, 'profile']);
            Route::get('customers/{customerId}/timeline',        [CustomerDomainController::class, 'timeline']);
            Route::get('customers/{customerId}/metrics',         [CustomerDomainController::class, 'metrics']);
            Route::get('customers/{customerId}/tags',            [CustomerDomainController::class, 'customerTags']);
            Route::post('customers/{customerId}/tags/{tagId}',   [CustomerDomainController::class, 'assignTag']);
            Route::delete('customers/{customerId}/tags/{tagId}', [CustomerDomainController::class, 'removeTag']);

            // Tag management (write restricted to owner in controller)
            Route::get('tags',             [CustomerDomainController::class, 'indexTags']);
            Route::post('tags',            [CustomerDomainController::class, 'storeTag']);
            Route::put('tags/{tagId}',     [CustomerDomainController::class, 'updateTag']);
            Route::delete('tags/{tagId}',  [CustomerDomainController::class, 'destroyTag']);
        });

    // ─── CRM — customer buying habits (read-only) ───────────────────────
    // Dispatchers (the shop's admins) too, where the owner switched follow-up & promo on (checked in the controller)
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,developer,merchant_ops,dispatcher'])
        ->prefix('crm')
        ->group(function () {
            Route::get('customer-habits', [CrmController::class, 'customerHabits']);
            Route::get('follow-ups',  [CrmController::class, 'followUps']);
            Route::post('follow-ups', [CrmController::class, 'markFollowUps']);
        });

    // ─── Follow-up & promo from the admins' own WhatsApp (click-to-chat, see Outreach) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,developer'])->prefix('whatsapp/outreach')->group(function () {
        Route::get('/',                [\App\Http\Controllers\Api\V1\OutreachController::class, 'show']);
        Route::put('/',                [\App\Http\Controllers\Api\V1\OutreachController::class, 'update']);
        Route::post('promos',          [\App\Http\Controllers\Api\V1\OutreachController::class, 'savePromo']);
        Route::put('promos/{promo}',   [\App\Http\Controllers\Api\V1\OutreachController::class, 'savePromo'])->whereNumber('promo');
        Route::delete('promos/{promo}', [\App\Http\Controllers\Api\V1\OutreachController::class, 'deletePromo'])->whereNumber('promo');
    });
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,developer,merchant_ops,dispatcher'])->prefix('crm/outreach')->group(function () {
        Route::get('customers/{customer}',          [\App\Http\Controllers\Api\V1\OutreachController::class, 'options'])->whereNumber('customer');
        Route::post('open',                          [\App\Http\Controllers\Api\V1\OutreachController::class, 'open'])->middleware('throttle:60,1');
        Route::put('customers/{customer}/consent',  [\App\Http\Controllers\Api\V1\OutreachController::class, 'consent'])->whereNumber('customer');
    });

    // ─── SALES SUMMARY & BILLING (the merchant's own; billing itself is owner-only inside the controller) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,dispatcher,developer,merchant_ops'])
        ->prefix('billing')
        ->group(function () {
            Route::get('summary',                          [MerchantBillingController::class, 'summary']);
            Route::get('account',                          [MerchantBillingController::class, 'account']);
            Route::get('invoices/{invoice}',               [MerchantBillingController::class, 'invoice'])->whereNumber('invoice');
            Route::post('invoices/{invoice}/payment',      [MerchantBillingController::class, 'reportPayment'])->whereNumber('invoice');
        });

    // ─── BUSINESS INTELLIGENCE (Phase 4.1 — role-gated inside controller) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner,developer,merchant_ops'])
        ->prefix('bi')
        ->group(function () {
            // Existing BI endpoints — DO NOT MODIFY (backward compatibility)
            Route::get('overview',   [BusinessIntelligenceController::class, 'overview']);
            Route::get('customers',  [BusinessIntelligenceController::class, 'customers']);
            Route::get('operations', [BusinessIntelligenceController::class, 'operations']);
            Route::get('drivers',    [BusinessIntelligenceController::class, 'drivers']);
            Route::get('branches',   [BusinessIntelligenceController::class, 'branches']);
            Route::get('products',   [BusinessIntelligenceController::class, 'products']);
            Route::get('areas',      [BusinessIntelligenceController::class, 'areas']);
            Route::get('attention',  [BusinessIntelligenceController::class, 'attention']);

            // ─── Growth Dashboard V1 (GD1) ────────────────────────────────────
            Route::prefix('growth')->group(function () {
                Route::get('executive', [GrowthDashboardController::class, 'executive']);
                Route::get('sales',     [GrowthDashboardController::class, 'sales']);
                Route::get('revenue-trend', [GrowthDashboardController::class, 'revenueTrend']);
                Route::get('customers', [GrowthDashboardController::class, 'customers']);
                Route::get('reports',    [GrowthDashboardController::class, 'reports']);
                Route::get('operations', [GrowthDashboardController::class, 'operations']);
                Route::get('whatsapp-ads', [GrowthDashboardController::class, 'whatsappAds']);

                Route::apiResource('marketing', MarketingCampaignController::class)
                    ->parameters(['marketing' => 'marketingCampaign'])
                    ->middleware('block_viewing_writes');
                Route::apiResource('goals', GoalController::class)
                    ->parameters(['goals' => 'merchantGoal'])
                    ->except(['show'])
                    ->middleware('block_viewing_writes');
            });
        });

    // ─── CHATBOT TEXTS (owner) — the page Hontal shows per merchant; every change waits for Hontal ───
    Route::middleware(['auth:sanctum', 'role:merchant_owner'])->prefix('chatbot')->group(function () {
        Route::get('/',                    [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'index']);
        Route::put('texts/{key}',          [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'saveText'])->where('key', '[a-z_]+');
        Route::put('texts/{key}/switch',   [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'switchText'])->where('key', '[a-z_]+');
        Route::post('questions',           [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'storeQuestion']);
        Route::put('questions/{id}',       [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'updateQuestion'])->whereNumber('id');
        Route::delete('questions/{id}',    [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'destroyQuestion'])->whereNumber('id');
        Route::delete('{id}/pending',      [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'cancel'])->whereNumber('id');
        Route::post('test',                [\App\Http\Controllers\Api\V1\ChatbotReplyController::class, 'test']);
    });

    // ─── WHATSAPP NOTIFICATIONS (owner) — everything off until the merchant switches it on ───
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner'])->prefix('whatsapp')->group(function () {
        Route::get('settings',              [WhatsAppSettingsController::class, 'show']);
        Route::put('settings',              [WhatsAppSettingsController::class, 'updateSettings']);
        Route::post('account',              [WhatsAppSettingsController::class, 'connect']);
        Route::post('account/refresh',      [WhatsAppSettingsController::class, 'refresh']);
        Route::post('account/meta-check',   [WhatsAppSettingsController::class, 'metaCheck'])->middleware('throttle:6,1');
        Route::delete('account',            [WhatsAppSettingsController::class, 'disconnect']);
        Route::post('test',                 [WhatsAppSettingsController::class, 'test']);
        Route::get('templates',             [WhatsAppSettingsController::class, 'templates']);
        Route::post('templates',            [WhatsAppSettingsController::class, 'storeTemplate']);
        Route::post('templates/sync',       [WhatsAppSettingsController::class, 'syncTemplates']);
        Route::put('templates/{template}',  [WhatsAppSettingsController::class, 'updateTemplate']);
        Route::delete('templates/{template}', [WhatsAppSettingsController::class, 'destroyTemplate']);
        Route::get('attention',             [WhatsAppSettingsController::class, 'attention']);
        Route::post('conversations/{conversation}/resolve', [WhatsAppSettingsController::class, 'resolveAttention']);
        Route::post('templates/copy-standard', [WhatsAppSettingsController::class, 'copyStandardTemplates']);
        Route::post('templates/{template}/submit', [WhatsAppSettingsController::class, 'submitTemplate']);
    });

    // ─── CHAT DATA (owner): consent, retention, own export, delete all ───
    Route::middleware(['auth:sanctum', 'role:merchant_owner'])->prefix('chat-data')->group(function () {
        Route::get('/',              [\App\Http\Controllers\Api\V1\ChatDataController::class, 'show']);
        Route::put('settings',       [\App\Http\Controllers\Api\V1\ChatDataController::class, 'settings']);
        Route::post('export/preview', [\App\Http\Controllers\Api\V1\ChatDataController::class, 'exportPreview']);
        Route::post('export',        [\App\Http\Controllers\Api\V1\ChatDataController::class, 'export'])->middleware('throttle:20,1');
        Route::post('delete-all',    [\App\Http\Controllers\Api\V1\ChatDataController::class, 'deleteAll'])->middleware('throttle:5,1');
    });

    // ─── PUBLIC BUSINESS PAGE (the owner publishes it and picks what shows) ───
    Route::middleware(['auth:sanctum', 'role:merchant_owner'])->group(function () {
        Route::get('business-page', [\App\Http\Controllers\Api\V1\BusinessPageController::class, 'show']);
        Route::put('business-page', [\App\Http\Controllers\Api\V1\BusinessPageController::class, 'update']);
    });

    // ─── WHATSAPP EMBEDDED SIGNUP ("Hubungkan WhatsApp": merchant owners and Hontal admins) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,merchant_owner', 'throttle:10,1'])
        ->post('whatsapp/embedded-signup', [\App\Http\Controllers\Api\V1\WhatsAppSignupController::class, 'complete']);

    // ─── CHAT ORDERS (order via WhatsApp chat; marking a transfer paid is owner/admin only) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner,dispatcher,merchant_ops'])->prefix('whatsapp')->group(function () {
        Route::get('intakes',                              [WhatsAppIntakeController::class, 'index']);
        Route::get('intakes/{intake}',                     [WhatsAppIntakeController::class, 'show']);
        Route::get('intakes/{intake}/proof',               [WhatsAppIntakeController::class, 'proof']);
        Route::post('intakes/{intake}/prices',             [WhatsAppIntakeController::class, 'setPrices']);
        Route::post('intakes/{intake}/approve-area',       [WhatsAppIntakeController::class, 'approveArea']);
        Route::post('intakes/{intake}/mark-paid',          [WhatsAppIntakeController::class, 'markPaid']);
        Route::post('intakes/{intake}/resume',             [WhatsAppIntakeController::class, 'resume']);
        Route::post('intakes/{intake}/cancel',             [WhatsAppIntakeController::class, 'cancel']);
        Route::post('intakes/{intake}/close-followup',     [WhatsAppIntakeController::class, 'closeFollowUp']);
        Route::get('chats',                                [WhatsAppIntakeController::class, 'chats']);
        Route::get('messages/{message}/media',             [WhatsAppIntakeController::class, 'media']);
        Route::post('chats/{conversation}/start-order',    [WhatsAppIntakeController::class, 'start']);
        Route::post('chats/{conversation}/handled',        [WhatsAppIntakeController::class, 'handled']);
    });

    // ─── USER MANAGEMENT (developer / super_admin / merchant_owner) ───
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner'])->group(function () {
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
        Route::apiResource('users', UserController::class);
    });

    // ─── SUPER ADMIN PLATFORM ROUTES (Phase 5.2 / 5.2A / 5.3) ──────────────
    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin')->group(function () {

        // Chat data per merchant: imports of WhatsApp chat exports, exports, Hontal's switches (consent-gated, audited)
        Route::prefix('chat-data')->group(function () {
            Route::get('merchants',                                [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'merchants']);
            Route::get('merchants/{merchant}',                    [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'show'])->whereNumber('merchant');
            Route::put('merchants/{merchant}/settings',           [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'settings'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/import/preview',    [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'importPreview'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/import/again',      [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'importAgain'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/import',            [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'importSave'])->whereNumber('merchant');
            Route::delete('batches/{batch}',                      [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'deleteBatch'])->whereNumber('batch');
            Route::post('merchants/{merchant}/export/preview',    [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'exportPreview'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/export',            [\App\Http\Controllers\Api\V1\Admin\ChatDataController::class, 'export'])->whereNumber('merchant')->middleware('throttle:20,1');
        });

        // Bot training per merchant: analysis, knowledge base, drafts, evaluation, shadow mode (consent, anonymized)
        Route::prefix('bot-training/merchants/{merchant}')->whereNumber('merchant')->group(function () {
            Route::get('/',                          [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'show']);
            Route::post('analyze',                   [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'analyze'])->middleware('throttle:6,1');
            Route::get('labels',                     [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'labels']);
            Route::put('labels/{label}',            [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'relabel'])->whereNumber('label');
            Route::post('drafts',                    [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'drafts'])->middleware('throttle:4,1');
            Route::post('kb',                        [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'saveEntry']);
            Route::put('kb/{entry}',                [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'saveEntry'])->whereNumber('entry');
            Route::post('kb/{entry}/{action}',     [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'entryAction'])->whereNumber('entry')->whereIn('action', ['approve', 'reject', 'archive']);
            Route::post('kb-bulk',                   [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'bulkEntries']);
            Route::get('kb-versions/{key}',         [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'versions']);
            Route::put('style',                      [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'saveStyle']);
            Route::post('style/{style}/approve',    [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'approveStyle'])->whereNumber('style');
            Route::post('examples',                  [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'saveExample']);
            Route::post('examples/{example}/{action}', [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'exampleAction'])->whereNumber('example')->whereIn('action', ['approve', 'reject', 'archive']);
            Route::post('examples-bulk',             [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'bulkExamples']);
            Route::post('eval-sets',                 [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'createEvalSet']);
            Route::post('eval-sets/{set}/run',      [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'runEval'])->whereNumber('set')->middleware('throttle:4,1');
            Route::get('eval-runs/{run}',           [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'evalRun'])->whereNumber('run');
            Route::put('eval-results/{result}',     [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'rateResult'])->whereNumber('result');
            Route::get('shadow',                     [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'shadow']);
            Route::put('shadow/{draft}',            [\App\Http\Controllers\Api\V1\Admin\BotTrainingController::class, 'rateShadow'])->whereNumber('draft');
        });

        // WhatsApp Embedded Signup: accounts clients shared, attaching them to merchants, Hontal's Meta app
        Route::prefix('whatsapp')->group(function () {
            $c = \App\Http\Controllers\Api\V1\Admin\WhatsAppOnboardingController::class;
            Route::get('onboarding',                           [$c, 'index']);
            Route::put('onboarding/meta',                      [$c, 'saveCredentials']);
            Route::post('onboarding/discover',                 [$c, 'discover']);
            Route::post('onboarding/{onboarding}/refresh',     [$c, 'refresh'])->whereNumber('onboarding');
            Route::post('onboarding/{onboarding}/attach',      [$c, 'attach'])->whereNumber('onboarding');
            Route::post('onboarding/{onboarding}/sync',        [$c, 'sync'])->whereNumber('onboarding');
            Route::post('onboarding/{onboarding}/templates',   [$c, 'copyTemplates'])->whereNumber('onboarding');
            Route::get('onboarding/{onboarding}/templates',    [$c, 'templates'])->whereNumber('onboarding');
            Route::post('onboarding/{onboarding}/ignore',      [$c, 'ignore'])->whereNumber('onboarding');
            Route::post('accounts/{account}/meta-check',       [$c, 'metaCheck'])->whereNumber('account')->middleware('throttle:12,1');
        });

        // The owners' chatbot texts: which merchants see the page, and approving their changes
        Route::prefix('chatbot')->group(function () {
            Route::get('merchants',                       [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'merchants']);
            Route::get('merchants/{merchant}',            [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'merchant'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/visibility', [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'visibility'])->whereNumber('merchant');
            Route::get('pending',                         [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'pending']);
            Route::post('approve',                        [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'approveMany']);
            Route::post('{id}/approve',                   [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'approve'])->whereNumber('id');
            Route::post('{id}/reject',                    [\App\Http\Controllers\Api\V1\Admin\ChatbotReplyController::class, 'reject'])->whereNumber('id');
        });

        // Hontal Delivery billing: agreements, monthly commission / subscription invoices, manual payment verification
        Route::prefix('billing')->group(function () {
            Route::get('overview',                                [BillingController::class, 'overview']);
            Route::get('settings',                                [BillingController::class, 'settings']);
            Route::put('settings',                                [BillingController::class, 'updateSettings']);
            Route::get('merchants/{merchant}',                    [BillingController::class, 'merchant'])->whereNumber('merchant');
            Route::post('merchants/{merchant}/agreements',        [BillingController::class, 'storeAgreement'])->whereNumber('merchant');
            Route::patch('agreements/{agreement}',                [BillingController::class, 'updateAgreement']);
            Route::post('agreements/{agreement}/activate',        [BillingController::class, 'activate']);
            Route::post('agreements/{agreement}/end',             [BillingController::class, 'end']);
            Route::get('agreements/{agreement}/preview',          [BillingController::class, 'preview']);
            Route::post('agreements/{agreement}/invoices',        [BillingController::class, 'issue']);
            Route::post('agreements/{agreement}/setup-invoices',  [BillingController::class, 'issueSetup']);
            Route::get('agreements/{agreement}/baseline',         [BillingController::class, 'baseline']);
            Route::post('agreements/{agreement}/baseline/start',  [BillingController::class, 'startBaseline']);
            Route::post('agreements/{agreement}/baseline/lock',   [BillingController::class, 'lockBaseline']);
            Route::post('agreements/{agreement}/baseline/correct', [BillingController::class, 'correctBaseline']);
            Route::post('merchants/{merchant}/customer-import',   [BillingController::class, 'customerImport'])->whereNumber('merchant');
            Route::get('invoices/{invoice}',                      [BillingController::class, 'invoice']);
            Route::post('invoices/{invoice}/paid',                [BillingController::class, 'markPaid']);
            Route::post('invoices/{invoice}/void',                [BillingController::class, 'void']);
        });

        // Phase 5.3 — Platform Dashboard
        Route::get('dashboard',                [PlatformDashboardController::class, 'dashboard']);
        Route::get('health',                   [PlatformDashboardController::class, 'health']);
        Route::get('activity',                 [PlatformDashboardController::class, 'activity']);
        Route::get('search',                   [PlatformDashboardController::class, 'search']);
        Route::get('analytics/google-api',     [PlatformDashboardController::class, 'googleApiAnalytics']);

        // Phase 5.3 — Platform Settings
        Route::get('platform/settings',        [PlatformSettingsController::class, 'index']);
        Route::patch('platform/settings',      [PlatformSettingsController::class, 'update']);

        // Applications
        Route::get('applications',                                    [ApplicationController::class, 'index']);
        Route::post('applications',                                   [ApplicationController::class, 'store']);
        Route::get('applications/{application}',                      [ApplicationController::class, 'show']);
        Route::patch('applications/{application}',                    [ApplicationController::class, 'update']);
        Route::patch('applications/{application}/approve',            [ApplicationController::class, 'approve']);
        Route::patch('applications/{application}/approve-kirim',      [ApplicationController::class, 'approveAsKirim']);
        Route::patch('applications/{application}/reject',             [ApplicationController::class, 'reject']);
        Route::patch('applications/{application}/request-info',       [ApplicationController::class, 'requestInfo']);
        Route::patch('applications/{application}/notes',              [ApplicationController::class, 'notes']);
        Route::delete('applications/{application}',                   [ApplicationController::class, 'destroy']);

        // Merchant directory & management
        Route::get('merchants/growth-targets',                         [AdminMerchantController::class, 'growthTargets']);
        Route::get('merchants',                                        [AdminMerchantController::class, 'index']);
        Route::get('merchants/{merchant}',                             [AdminMerchantController::class, 'show']);
        Route::patch('merchants/{merchant}/status',                    [AdminMerchantController::class, 'updateStatus']);
        Route::get('merchants/{merchant}/users',                       [AdminMerchantController::class, 'users']);
        Route::get('merchants/{merchant}/delivery-summary',            [AdminMerchantController::class, 'deliverySummary']);
        Route::get('merchants/{merchant}/features',                    [AdminMerchantController::class, 'features']);
        Route::patch('merchants/{merchant}/features/{featureKey}',     [AdminMerchantController::class, 'updateFeature']);
        Route::get('merchants/{merchant}/usage',                       [AdminMerchantController::class, 'usage']);
        Route::get('merchants/{merchant}/activity',                    [AdminMerchantController::class, 'activity']);
        // Phase 5.3 — Support Console
        Route::get('merchants/{merchant}/support',                     [AdminMerchantController::class, 'supportConsole']);
        Route::patch('merchants/{merchant}/support-notes',             [AdminMerchantController::class, 'updateSupportNotes']);
        Route::patch('merchants/{merchant}/users/{user}/reset-password', [AdminMerchantController::class, 'resetUserPassword']);
        Route::patch('merchants/{merchant}/users/{user}/deactivate',   [AdminMerchantController::class, 'deactivateUser']);
        Route::patch('merchants/{merchant}/users/{user}/reactivate',   [AdminMerchantController::class, 'reactivateUser']);
        Route::delete('merchants/{merchant}/users/{user}',             [AdminMerchantController::class, 'deleteUser']);

        // Plans (CRUD + lifecycle)
        Route::get('plans',                  [PlanController::class, 'index']);
        Route::post('plans',                 [PlanController::class, 'store']);
        Route::get('plans/{plan}',           [PlanController::class, 'show']);
        Route::patch('plans/{plan}',         [PlanController::class, 'update']);
        Route::patch('plans/{plan}/toggle',  [PlanController::class, 'toggle']);
        Route::post('plans/{plan}/duplicate',[PlanController::class, 'duplicate']);
        Route::patch('plans/{plan}/archive', [PlanController::class, 'archive']);
        Route::patch('plans/{id}/restore',   [PlanController::class, 'restore']);
        Route::delete('plans/{plan}',        [PlanController::class, 'destroy']);

        // Subscriptions (view + lifecycle actions)
        Route::get('subscriptions',                                    [SubscriptionController::class, 'index']);
        Route::get('subscriptions/{subscription}',                     [SubscriptionController::class, 'show']);
        Route::patch('subscriptions/{subscription}/change-plan',       [SubscriptionController::class, 'changePlan']);
        Route::patch('subscriptions/{subscription}/pause',             [SubscriptionController::class, 'pause']);
        Route::patch('subscriptions/{subscription}/resume',            [SubscriptionController::class, 'resume']);
        Route::patch('subscriptions/{subscription}/extend-trial',      [SubscriptionController::class, 'extendTrial']);
        Route::patch('subscriptions/{subscription}/activate',          [SubscriptionController::class, 'activate']);
        Route::patch('subscriptions/{subscription}/expire',            [SubscriptionController::class, 'expire']);
        Route::patch('subscriptions/{subscription}/cancel',            [SubscriptionController::class, 'cancel']);
        Route::post('subscriptions/{subscription}/grant-credits',      [CreditPackController::class, 'grantCredits']);

        // Credit pack options
        Route::get('credit-packs', [CreditPackController::class, 'index']);

        // Release checklist / system health
        Route::get('release-checklist', [PlatformDashboardController::class, 'releaseChecklist']);

        // Trial Merchant provisioning (RC1)
        Route::post('trial-merchants',               [TrialMerchantController::class, 'create']);
        Route::delete('trial-merchants/{merchant}',  [TrialMerchantController::class, 'destroy']);

        // Customer Intelligence — cross-merchant search (super_admin only)
        Route::get('customers/search', [AdminCustomerController::class, 'search']);

        // Convert a Sistem merchant to Kirim type
        Route::post('merchants/{merchant}/convert-kirim', [AdminMerchantController::class, 'convertToKirim']);

        // Hontal Kirim admin — merchant management + internal team
        Route::prefix('kirim')->group(function () {
            Route::get('merchants',                            [KirimAdminController::class, 'merchants']);
            Route::post('merchants',                           [KirimAdminController::class, 'createMerchant']);
            Route::post('merchants/topup',                     [KirimAdminController::class, 'topup']);
            Route::get('merchants/{merchant}',                 [KirimAdminController::class, 'show']);
            Route::post('merchants/{merchant}/convert-sistem', [KirimAdminController::class, 'convertToSistem']);
            Route::get('team/dispatchers',    [KirimAdminController::class, 'dispatchers']);
            Route::get('team/drivers',        [KirimAdminController::class, 'mitraDrivers']);
            Route::post('team/dispatchers',   [KirimAdminController::class, 'createDispatcher']);
            Route::post('team/drivers',       [KirimAdminController::class, 'createMitraDriver']);
        });

        // CRM Prospects — literal routes must precede resource to avoid capture
        Route::get('crm/stats',            [CrmProspectController::class, 'stats']);
        Route::get('crm/template',         [CrmProspectController::class, 'templateDownload']);
        Route::post('crm/import',          [CrmProspectController::class, 'import']);
        Route::post('crm/import/preview',  [CrmProspectController::class, 'importPreview']);
        Route::apiResource('crm', CrmProspectController::class)->parameters(['crm' => 'crmProspect']);

        // CRM Activities (per prospect)
        Route::get('crm/{crmProspect}/activities',               [CrmProspectController::class, 'listActivities']);
        Route::post('crm/{crmProspect}/activities',              [CrmProspectController::class, 'storeActivity']);
        Route::delete('crm/{crmProspect}/activities/{activity}', [CrmProspectController::class, 'destroyActivity']);

        // CRM Message Templates (RC1 Hotfix)
        Route::get('crm-templates',                               [CrmMessageTemplateController::class, 'index']);
        Route::post('crm-templates',                              [CrmMessageTemplateController::class, 'store']);
        Route::patch('crm-templates/{crmMessageTemplate}',       [CrmMessageTemplateController::class, 'update']);
        Route::delete('crm-templates/{crmMessageTemplate}',      [CrmMessageTemplateController::class, 'destroy']);
        Route::post('crm-templates/{crmMessageTemplate}/preview', [CrmMessageTemplateController::class, 'preview']);
    });

    // ─── HONTAL KIRIM — MERCHANT-FACING ──────────────────────────────
    // Accessible to Kirim merchants: owner, ops, and platform roles.
    // Dispatcher (Sistem role) and kasir are excluded — they use different flows.
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner,merchant_ops'])
        ->prefix('kirim')
        ->group(function () {
            // Depot management (pickup points for Kirim orders)
            Route::apiResource('depots', DepotController::class);

            // Kirim order creation and list (merchant sees only their own orders via MerchantScope)
            Route::get('orders',  [KirimOrderController::class, 'index']);
            Route::post('orders', [KirimOrderController::class, 'store']);

            // Credit balance + ledger (merchant-facing)
            Route::get('balance',      [KirimCreditController::class, 'balance']);
            Route::get('transactions', [KirimCreditController::class, 'transactions']);
        });

    // ─── HONTAL KIRIM — DISPATCHER CONSOLE ───────────────────────────
    // Cross-tenant: merchant_id = NULL users bypass MerchantScope.
    // Layer 2 (controller-level) scopes every query to batch-context orders only.
    Route::middleware(['auth:sanctum', 'role:hontal_dispatcher,super_admin,developer'])
        ->prefix('kirim/dispatch')
        ->group(function () {
            // Batch queue (kept for legacy)
            Route::get('batches',                      [KirimDispatchController::class, 'batches']);
            Route::get('batches/{batch}/orders',       [KirimDispatchController::class, 'batchOrders']);
            Route::post('batches/{batch}/close',       [KirimDispatchController::class, 'closeBatch']);

            // Delivery date queue (primary view)
            Route::get('delivery-dates',               [KirimDispatchController::class, 'deliveryDates']);
            Route::get('orders-by-date',               [KirimDispatchController::class, 'ordersByDate']);

            // Route builder + active routes
            Route::get('drivers',                      [KirimDispatchController::class, 'drivers']);
            Route::post('preview-route',               [KirimDispatchController::class, 'previewRoute']);
            Route::post('routes',                      [KirimDispatchController::class, 'createRoute']);
            Route::get('routes/{route}',               [KirimDispatchController::class, 'routeDetail']);
            Route::delete('routes/{route}',            [KirimDispatchController::class, 'cancelRoute']);
            Route::get('active-routes',                [KirimDispatchController::class, 'activeRoutes']);

            // Admin top-up
            Route::post('topup',                       [KirimDispatchController::class, 'topup']);
        });

    // ─── INVENTORY (feature-gated per merchant: `inventory`) ──────────
    // kasir can read stock; only owner/platform roles can change products or stock.
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner,kasir', 'feature:inventory'])
        ->prefix('inventory')
        ->group(function () {
            Route::get('summary',            [StockController::class, 'summary']);
            Route::get('products',           [InventoryProductController::class, 'index']);
            Route::get('products/{product}', [InventoryProductController::class, 'show']);
            Route::get('movements',          [StockController::class, 'movements']);

            Route::middleware('role:super_admin,developer,merchant_owner')->group(function () {
                Route::post('products',              [InventoryProductController::class, 'store']);
                Route::post('products/bulk',         [InventoryProductController::class, 'bulk']);
                Route::put('products/{product}',     [InventoryProductController::class, 'update']);
                Route::delete('products/{product}',  [InventoryProductController::class, 'destroy']);
                Route::post('stock-in',              [StockController::class, 'stockIn']);
                Route::post('stock-out',             [StockController::class, 'stockOut']);
                Route::post('adjustments',           [StockController::class, 'adjust']);
            });
        });

    // ─── POS / KASIR (feature-gated per merchant: `pos`) ─────────────
    Route::middleware(['auth:sanctum', 'role:super_admin,developer,merchant_owner,kasir', 'feature:pos'])
        ->prefix('pos')
        ->group(function () {
            Route::get('products',                   [PosController::class, 'products']);
            Route::get('transactions',               [PosController::class, 'index']);
            Route::post('transactions',              [PosController::class, 'store']);
            Route::get('transactions/{transaction}', [PosController::class, 'show']);
        });

    // ─── DRIVER APP ROUTES ────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'role:driver'])->prefix('driver')->group(function () {
        Route::get('me',                        [DriverAppController::class, 'me']);
        Route::get('today',                     [DriverAppController::class, 'today']);
        Route::patch('location',                [DriverAppController::class, 'updateLocation']);
        Route::patch('status',                  [DriverAppController::class, 'updateStatus']);
        Route::post('stops/{stopId}/deliver',         [DriverAppController::class, 'deliver']);
        Route::post('stops/{stopId}/fail',            [DriverAppController::class, 'fail']);
        Route::post('depart',                         [DriverAppController::class, 'depart']);
        // Kirim pooled route stops
        Route::post('pooled-stops/{stopId}/complete', [DriverAppController::class, 'completePooledStop']);
        Route::post('pooled-stops/{stopId}/fail',     [DriverAppController::class, 'failPooledStop']);
        Route::get('history',                         [DriverAppController::class, 'history']);
    });
});
