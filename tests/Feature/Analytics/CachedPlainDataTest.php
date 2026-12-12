<?php

namespace Tests\Feature\Analytics;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\User;
use App\Services\FeatureManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BI pages read their figures from the cache on the second load. Production caches in files and
 * never restores objects (cache.serializable_classes = false), so anything cached must be plain
 * data: a cached Collection came back as an incomplete object and the Sales page failed.
 */
class CachedPlainDataTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'file', 'cache.serializable_classes' => false]);
        app('cache')->store('file')->flush();
        // The analytics queries use MySQL's DATE_FORMAT; the same on the SQLite test database
        DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($value, $format) => $value === null ? null
            : Carbon::parse($value)->format(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's'])), 2);
        $this->travelTo(Carbon::parse('2026-12-12 10:00:00'));
        $this->merchant = Merchant::factory()->create();
        app(FeatureManager::class)->enable($this->merchant, 'business_intelligence');
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id]);
        $customer = Customer::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'customer_name' => 'Pelanggan A',
            'phone' => '0812', 'vip_level' => 'gold', 'cluster' => 'Utara']);
        // Delivered orders: Oct Rp 300.000, Nov Rp 500.000, Dec 1–12 Rp 200.000; Nov 1–12 Rp 150.000 of it
        foreach ([['2026-10-05', 300000], ['2026-11-03', 150000], ['2026-11-20', 350000], ['2026-12-02', 200000]] as [$day, $value]) {
            DeliveryOrder::factory()->create(['merchant_id' => $this->merchant->id, 'customer_id' => $customer->id, 'status' => 'delivered',
                'order_value' => $value, 'product_name' => 'Telur x1', 'delivered_at' => "{$day} 09:00:00", 'order_created_at' => "{$day} 08:00:00"]);
        }
    }

    protected function tearDown(): void
    {
        app('cache')->store('file')->flush();
        parent::tearDown();
    }

    public function test_the_sales_and_customers_pages_load_again_from_the_cache(): void
    {
        foreach (['/api/v1/bi/growth/sales', '/api/v1/bi/growth/customers', '/api/v1/bi/growth/revenue-trend?months=12'] as $url) {
            $first = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data');
            $again = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data'); // from the cache now
            $this->assertEquals($first, $again, $url);
        }
        $sales = $this->actingAs($this->owner)->getJson('/api/v1/bi/growth/sales')->json('data');
        $this->assertIsString($sales['top_customers'][0]['customer_name']); // rows as plain arrays, as before
        $this->assertSame('Utara', $sales['top_areas'][0]['cluster']);
    }

    public function test_a_platform_user_without_a_merchant_gets_a_clear_403(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
        foreach (['revenue-trend', 'executive', 'sales'] as $page) {
            $this->actingAs($admin)->getJson("/api/v1/bi/growth/{$page}")->assertForbidden()->assertJsonPath('message', 'No merchant context.');
        }
        $this->actingAs($admin)->getJson("/api/v1/bi/growth/revenue-trend?merchant_id={$this->merchant->id}")->assertOk();
    }

    public function test_monthly_revenue_for_the_progress_chart(): void
    {
        $data = $this->actingAs($this->owner)->getJson('/api/v1/bi/growth/revenue-trend?months=6')->assertOk()->json('data');
        $this->assertSame(6, $data['months']);
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], array_column($data['rows'], 'year_month'));
        $this->assertEquals([0, 0, 0, 300000, 500000, 200000], array_column($data['rows'], 'revenue'));
        $this->assertSame([false, false, false, false, false, true], array_column($data['rows'], 'is_current'));
        $this->assertEquals(150000, $data['previous_same_period_revenue']); // 1–12 Nov, like for like with 1–12 Dec
        $this->assertSame(12, $data['day_of_month']);
        $this->assertCount(12, $this->actingAs($this->owner)->getJson('/api/v1/bi/growth/revenue-trend?months=12')->json('data.rows'));
        $this->assertSame(6, $this->actingAs($this->owner)->getJson('/api/v1/bi/growth/revenue-trend?months=99')->json('data.months'));

        $driver = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($driver)->getJson('/api/v1/bi/growth/revenue-trend')->assertForbidden();
    }
}
