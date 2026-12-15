<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantBranch;
use App\Models\MerchantCashier;
use App\Models\MerchantCluster;
use App\Models\MerchantFeature;
use App\Models\MerchantSetting;
use App\Models\MerchantSubscription;
use App\Models\OrderLineItem;
use App\Models\PlatformPlan;
use App\Models\Product;
use App\Models\ProductCatalog;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\VipConfig;
use App\Models\WaOnboarding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Meta App Review tenant: one isolated merchant ("Hontal Review Merchant") with a reviewer
 * owner account and demo data in Bandung, linked to no real client. It is recognised by its slug
 * AND the meta_review_tenant flag; resetting refuses any other merchant.
 *
 * Its WhatsApp starts unconnected so the reviewer can run Embedded Signup. The 12-month
 * subscription costs nothing: Hontal bills only through agreements/invoices a Hontal admin
 * creates, and none is created here.
 */
class ReviewTenant
{
    public const SLUG = 'hontal-review-merchant';
    public const NAME = 'Hontal Review Merchant';
    public const MARKER = 'meta_review_tenant';

    /** Every merchant feature, except Hontal Kirim (a different, credit-billed service) */
    public const FEATURES = [
        self::MARKER, 'merchant_platform', 'customer_domain', 'executive_dashboard', 'business_intelligence',
        'customer_intelligence', 'insights', 'growth', 'vip_scoring', 'advanced_routing', 'whatsapp_notifications',
        'inventory', 'pos', 'chatbot_replies', 'legacy_customer_import',
        // Embedded Signup without the "only Hontal admins for now" note
        'whatsapp_signup',
    ];

    /** Clearly fake numbers (Indonesian 0800 is not a mobile prefix): nothing can reach a real person */
    private const FAKE_PHONES = ['080000000005', '080000000001', '080000000002', '080000000003', '080000000004'];

    /** Tables of the tenant that survive a reset: its configuration, not its demo data */
    private const KEEP = [
        'merchants', 'users', 'merchant_settings', 'merchant_features', 'merchant_subscriptions', 'merchant_branches',
        'merchant_cashiers', 'merchant_clusters', 'vip_configs', 'merchant_payment_methods', 'push_subscriptions',
        'merchant_activity_log', 'wa_onboardings',
    ];

    /** Demo data, children first, so foreign keys hold; any other merchant table follows */
    private const ORDER = [
        'wa_messages', 'ai_usage_logs', 'wa_intakes', 'wa_history_messages', 'wa_contacts', 'wa_conversations', 'wa_templates',
        'wa_accounts', 'tenant_wa_settings', 'chatbot_replies', 'admin_alerts',
        'pos_transaction_items', 'pos_transactions', 'stock_movements', 'commission_order_snapshots', 'crm_follow_ups',
        'route_sequence_changes', 'driver_locations', 'order_line_items',
        'hontal_kirim_credit_transactions', 'delivery_orders', 'routes', 'import_batches', 'depots',
        'customer_timelines', 'customer_profiles', 'customer_tags', 'customer_segments', 'customers', 'drivers',
        'product_units', 'products', 'product_catalog', 'marketing_campaigns', 'merchant_goals', 'google_api_usage_logs',
    ];

    public function find(): ?Merchant
    {
        $merchant = Merchant::withoutGlobalScopes()->where('slug', self::SLUG)->first();
        if ($merchant && !$this->isMarked($merchant)) {
            throw new RuntimeException('A merchant with the slug "' . self::SLUG . '" exists but is not the review tenant. Nothing was changed.');
        }
        return $merchant;
    }

    /**
     * Creates the tenant, its owner and the demo data, or brings an existing one up to date
     * (features, 12 months active, password). Never disconnects WhatsApp nor replaces demo data.
     *
     * @return array{merchant: Merchant, owner: User, created: bool, seeded: bool, password_set: bool}
     */
    public function ensure(string $email, ?string $password, ?string $demoPhone): array
    {
        $email = strtolower(trim($email));
        $taken = User::withoutGlobalScopes()->where('email', $email)->first();
        $merchant = $this->find();
        if ($taken && (!$merchant || (int) $taken->merchant_id !== (int) $merchant->id)) {
            throw new RuntimeException("The email {$email} already belongs to another Hontal account. Choose another REVIEWER_EMAIL.");
        }

        return DB::transaction(function () use ($email, $password, $demoPhone, $merchant) {
            $created = !$merchant;
            $merchant ??= $this->createMerchant($email);

            foreach (self::FEATURES as $feature) {
                MerchantFeature::updateOrCreate(['merchant_id' => $merchant->id, 'feature' => $feature], ['is_enabled' => true]);
                Cache::forget("feature:{$merchant->id}:{$feature}");
            }

            $plan = PlatformPlan::where('is_active', true)->orderByDesc('display_order')->first();
            MerchantSubscription::updateOrCreate(['merchant_id' => $merchant->id], [
                'plan_id' => $plan?->id, 'status' => 'active', 'started_at' => now(), 'expires_at' => now()->addMonths(12),
                'trial_ends_at' => null, 'billing_cycle' => 'yearly', 'next_invoice_date' => null,
            ]);

            $owner = User::withoutGlobalScopes()->where('email', $email)->first();
            $passwordSet = $password !== null && $password !== '';
            if (!$owner) {
                $owner = User::create([
                    'ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'name' => 'Meta Reviewer', 'email' => $email,
                    // Without REVIEWER_PASSWORD nobody can sign in until the command runs again with it
                    'password' => Hash::make($passwordSet ? $password : Str::random(48)), 'role' => 'merchant_owner', 'is_active' => true,
                ]);
            } else {
                $owner->forceFill(['role' => 'merchant_owner', 'is_active' => true] + ($passwordSet ? ['password' => Hash::make($password)] : []))->save();
            }

            $seeded = false;
            if (!Customer::withoutGlobalScopes()->where('merchant_id', $merchant->id)->exists()) {
                $this->seed($merchant, $demoPhone);
                $seeded = true;
            }

            return ['merchant' => $merchant, 'owner' => $owner, 'created' => $created, 'seeded' => $seeded, 'password_set' => $passwordSet];
        });
    }

    /**
     * Deletes the tenant's demo data and WhatsApp connection, then seeds the demo data again.
     * The merchant, its owner (and password), features and subscription stay.
     *
     * @return array<string, int> rows deleted per table
     */
    public function reset(?string $demoPhone): array
    {
        $merchant = $this->find();
        if (!$merchant) {
            throw new RuntimeException('No review tenant yet. Run php artisan hontal:create-reviewer first.');
        }
        $id = (int) $merchant->id;

        return DB::transaction(function () use ($merchant, $id, $demoPhone) {
            $deleted = [];

            // Accounts shared through Embedded Signup stay recorded, detached from the tenant
            WaOnboarding::where('merchant_id', $id)->update(['merchant_id' => null, 'wa_account_id' => null, 'status' => 'ignored']);
            WaOnboarding::where('requested_for_merchant_id', $id)->update(['requested_for_merchant_id' => null]);

            $orders = DB::table('delivery_orders')->where('merchant_id', $id)->pluck('id');
            $routes = DB::table('routes')->where('merchant_id', $id)->pluck('id');
            $customers = DB::table('customers')->where('merchant_id', $id)->pluck('id');
            // Child tables without merchant_id, by their parent's IDs
            foreach ([
                ['route_stops', 'route_id', $routes], ['route_stops', 'order_id', $orders], ['route_assignments', 'route_id', $routes],
                ['proof_of_deliveries', 'order_id', $orders], ['order_status_histories', 'order_id', $orders],
                ['order_status_history', 'order_id', $orders], ['pooled_stop_orders', 'order_id', $orders],
                ['customer_tag_assignments', 'customer_id', $customers],
            ] as [$table, $column, $ids]) {
                if ($ids->isNotEmpty() && Schema::hasTable($table)) {
                    foreach ($ids->chunk(500) as $chunk) {
                        $deleted[$table] = ($deleted[$table] ?? 0) + DB::table($table)->whereIn($column, $chunk)->delete();
                    }
                }
            }

            $rest = array_diff($this->merchantTables(), self::ORDER, self::KEEP);
            foreach (array_merge(self::ORDER, $rest) as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'merchant_id')) {
                    $deleted[$table] = ($deleted[$table] ?? 0) + DB::table($table)->where('merchant_id', $id)->delete();
                }
            }

            // Other users the reviewer may have created (dispatchers, drivers); the owner stays
            $deleted['users'] = User::withoutGlobalScopes()->where('merchant_id', $id)->where('role', '<>', 'merchant_owner')->delete();

            $this->seed($merchant, $demoPhone);
            return array_filter($deleted);
        });
    }

    public function isMarked(Merchant $merchant): bool
    {
        return MerchantFeature::where('merchant_id', $merchant->id)->where('feature', self::MARKER)->where('is_enabled', true)->exists();
    }

    // ── Creation and demo data ──────────────────────────────────────────────────────────

    private function createMerchant(string $email): Merchant
    {
        $merchant = Merchant::create([
            'ulid' => (string) Str::ulid(), 'company_name' => self::NAME, 'slug' => self::SLUG,
            'address' => 'Jl. Ir. H. Juanda No. 100, Bandung', 'phone' => '080000000000', 'email' => $email,
            'timezone' => 'Asia/Jakarta', 'merchant_type' => 'sistem',
        ]);
        // Marked at once, so find() recognises it even if a later step fails
        MerchantFeature::create(['merchant_id' => $merchant->id, 'feature' => self::MARKER, 'is_enabled' => true]);

        MerchantSetting::create([
            'merchant_id' => $merchant->id, 'depot_address' => 'Jl. Ir. H. Juanda No. 100, Bandung',
            'depot_latitude' => -6.8935, 'depot_longitude' => 107.6131,
            'routing_algorithm' => 'balanced', 'routing_mode' => 'balanced', 'max_stops_per_driver' => 20, 'klotter_size' => 10,
            'working_hours_start' => '07:00:00', 'working_hours_end' => '17:00:00', 'working_days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'],
            'tracking_expiry_hours' => 48, 'public_tracking_enabled' => true, 'driver_location_visible' => true,
            'batch_enforcement' => true, 'two_opt_enabled' => true,
        ]);
        MerchantBranch::create([
            'merchant_id' => $merchant->id, 'name' => 'Gudang Bandung', 'address' => 'Jl. Ir. H. Juanda No. 100, Bandung',
            'depot_latitude' => -6.8935, 'depot_longitude' => 107.6131, 'max_stops_per_driver' => 20, 'is_active' => true,
        ]);
        foreach (['standard' => 0, 'silver' => 50, 'gold' => 100, 'platinum' => 200] as $level => $score) {
            VipConfig::create(['merchant_id' => $merchant->id, 'vip_level' => $level, 'score_value' => $score]);
        }
        MerchantCashier::create(['merchant_id' => $merchant->id, 'name' => 'Kasir 1', 'is_active' => true]);
        MerchantCluster::create(['merchant_id' => $merchant->id, 'name' => 'Bandung Utara', 'is_active' => true]);
        return $merchant;
    }

    /** 5 customers in Bandung, 1 driver, 3 products and 3 orders (pending, assigned, delivered) */
    private function seed(Merchant $merchant, ?string $demoPhone): void
    {
        $m = $merchant->id;
        $people = [
            ['Ibu Siti Rahmawati', 'Jl. Ir. H. Juanda (Dago) No. 112, Coblong, Bandung', -6.8857, 107.6136],
            ['Bapak Agus Setiawan', 'Jl. RE Martadinata (Riau) No. 45, Bandung Wetan, Bandung', -6.9087, 107.6170],
            ['Ibu Dewi Lestari', 'Jl. Buah Batu No. 210, Lengkong, Bandung', -6.9351, 107.6268],
            ['Bapak Rudi Hartono', 'Jl. Dr. Setiabudi No. 77, Sukasari, Bandung', -6.8733, 107.5956],
            ['Warung Bu Tini', 'Jl. Cihampelas No. 18, Coblong, Bandung', -6.8990, 107.6048],
        ];
        $customers = [];
        foreach ($people as $i => [$name, $address, $lat, $lng]) {
            // The first customer gets the owner's own test phone; the others clearly fake numbers
            $phone = $i === 0 && $demoPhone ? $demoPhone : self::FAKE_PHONES[$i];
            $customers[] = Customer::create([
                'ulid' => (string) Str::ulid(), 'merchant_id' => $m, 'customer_name' => $name, 'phone' => $phone,
                'default_address' => $address, 'default_latitude' => $lat, 'default_longitude' => $lng,
                'location_source' => 'manual_pin', 'vip_level' => 'standard', 'is_active' => true,
            ]);
        }

        $driver = Driver::create([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $m, 'driver_name' => 'Asep Kurniawan', 'phone' => '080000000010',
            'vehicle_type' => 'motorcycle', 'vehicle_plate' => 'D 4321 RV', 'status' => 'available', 'is_active' => true,
        ]);

        $units = [];
        foreach ([
            ['Telur Omega 1 kg', 'TO-1KG', 'kg', 38000],
            ['Telur Omega 1 tray (30 butir)', 'TO-TRAY', 'tray', 65000],
            ['Telur Ayam Kampung 10 butir', 'TAK-10', 'pack', 32000],
        ] as [$name, $sku, $unit, $price]) {
            $product = Product::create(['merchant_id' => $m, 'name' => $name, 'sku' => $sku, 'category' => 'Telur', 'base_unit' => $unit,
                                        'stock_qty' => 100, 'default_cost' => (int) round($price * 0.8), 'low_stock_threshold' => 10, 'is_active' => true]);
            $units[] = [$product, ProductUnit::create(['merchant_id' => $m, 'product_id' => $product->id, 'unit_label' => $unit, 'conversion_to_base' => 1,
                                                       'selling_price' => $price, 'is_default' => true, 'is_active' => true, 'sort_order' => 0])];
            ProductCatalog::create(['merchant_id' => $m, 'name' => $name, 'usage_count' => 0]);
        }

        // Orders only for the fake-number customers: changing their status can never message a real phone
        $date = now()->format('Ymd');
        foreach ([
            [1, 0, 2, 'pending'],
            [2, 1, 1, 'assigned'],
            [3, 2, 3, 'delivered'],
        ] as $n => [$c, $p, $qty, $status]) {
            [$product, $unit] = $units[$p];
            $customer = $customers[$c];
            $total = $qty * (int) $unit->selling_price;
            $order = DeliveryOrder::create([
                'ulid' => (string) Str::ulid(), 'merchant_id' => $m, 'customer_id' => $customer->id,
                'order_number' => sprintf('REV-%s-%04d', $date, $n + 1), 'customer_name' => $customer->customer_name,
                'customer_phone' => $customer->phone, 'delivery_address' => $customer->default_address,
                'delivery_latitude' => $customer->default_latitude, 'delivery_longitude' => $customer->default_longitude,
                'product_name' => "{$product->name} x{$qty}", 'order_value' => $total, 'status' => $status,
                'driver_id' => $status === 'pending' ? null : $driver->id,
                'requested_delivery_date' => now()->format('Y-m-d'), 'payment_method' => 'cash', 'order_created_at' => now(),
                'assigned_at' => $status === 'pending' ? null : now(), 'delivered_at' => $status === 'delivered' ? now() : null,
            ]);
            OrderLineItem::create([
                'merchant_id' => $m, 'delivery_order_id' => $order->id, 'customer_id' => $customer->id, 'product_id' => $product->id,
                'product_unit_id' => $unit->id, 'name' => $product->name, 'unit' => $unit->unit_label, 'quantity' => $qty,
                'unit_price' => $unit->selling_price, 'line_total' => $total, 'source' => 'manual', 'position' => 0,
            ]);
        }
    }

    /** @return string[] every table with a merchant_id column */
    private function merchantTables(): array
    {
        return collect(Schema::getTables())->pluck('name')
            ->filter(fn ($t) => !in_array($t, ['merchants'], true) && Schema::hasColumn($t, 'merchant_id'))
            ->values()->all();
    }
}
