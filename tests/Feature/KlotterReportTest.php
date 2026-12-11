<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The klotter page: delivery times and durations per order and klotter, and the driver's distance and fuel estimate */
class KlotterReportTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;
    private Merchant $merchant;
    private User $owner;
    private Driver $driver;
    /** @var list<DeliveryOrder> stops 1..10 of a real route (anonymised) */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-08 12:00:00'));
        $this->fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/routing-two-drivers.json')), true);
        config(['services.heigit.key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.heigit.org/*' => fn (HttpRequest $r) => $this->matrix($r)]);

        $this->merchant = Merchant::factory()->create();
        [$lat, $lng] = $this->fixture['depot'];
        MerchantSetting::factory()->create(['merchant_id' => $this->merchant->id, 'depot_latitude' => $lat, 'depot_longitude' => $lng,
                                            'fuel_km_per_litre' => 40, 'fuel_price_per_litre' => 10000]);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id]);
        $this->driver = Driver::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'driver_name' => 'Driver A',
                                        'phone' => '0800', 'vehicle_plate' => 'D 1 AB']);

        // Klotter 1: stops 1–5 dispatched 07:20, on the way 07:30, delivered one by one; klotter 2: stops 6–10 at 09:00, three done
        $done = [1 => '07:40', 2 => '07:52', 3 => '08:05', 4 => '08:10', 5 => '08:30', 6 => '09:25', 7 => '09:31', 8 => '09:50'];
        foreach ($this->fixture['drivers'][0]['stops'] as $k => [$lat, $lng]) {
            $n = $k + 1;
            $order = DeliveryOrder::factory()->create([
                'merchant_id' => $this->merchant->id, 'product_name' => 'Telur x1', 'driver_id' => $this->driver->id,
                'status' => isset($done[$n]) ? 'delivered' : 'in_progress', 'requested_delivery_date' => '2026-12-08', 'route_sequence' => $n,
                'delivery_latitude' => $lat, 'delivery_longitude' => $lng,
                'assigned_at' => '2026-12-08 ' . ($n <= 5 ? '07:20:05' : '09:00:10'),
                'delivered_at' => isset($done[$n]) ? "2026-12-08 {$done[$n]}:00" : null,
            ]);
            DB::table('order_status_history')->insert(['order_id' => $order->id, 'from_status' => 'assigned', 'to_status' => 'in_progress',
                'created_at' => '2026-12-08 ' . ($n <= 5 ? '07:30:00' : '09:10:00')]);
            $this->orders[] = $order;
        }
        // A DATE column on MySQL/MariaDB; the same plain date here
        DB::table('delivery_orders')->whereIn('id', array_column($this->orders, 'id'))->update(['requested_delivery_date' => '2026-12-08']);
    }

    private function matrix(HttpRequest $r)
    {
        $points = array_merge([$this->fixture['depot']], $this->fixture['drivers'][0]['stops']);
        $index = array_map(function ($loc) use ($points) {
            foreach ($points as $k => $p) {
                if (abs($p[0] - $loc[1]) < 1e-6 && abs($p[1] - $loc[0]) < 1e-6) {
                    return $k;
                }
            }
            $this->fail('Unknown point');
        }, $r['locations']);
        return Http::response(['distances' => array_map(fn ($s) => array_map(fn ($t) => $this->fixture['drivers'][0]['road_m'][$index[$s]][$index[$t]], $r['destinations']), $r['sources'])]);
    }

    private function report(): array
    {
        return $this->actingAs($this->owner)->getJson('/api/v1/orders/klotters?date=2026-12-08')->assertOk()->json('data');
    }

    public function test_delivery_times_and_durations_add_up_per_klotter(): void
    {
        $driver = $this->report()['drivers'][0];
        [$k1, $k2] = $driver['klotters'];

        $this->assertSame([10, 12, 13, 5, 20], array_column($k1['orders'], 'duration_minutes')); // from 07:30 on the way
        $this->assertSame(60, $k1['total_minutes']);
        $this->assertSame('07:30', Carbon::parse($k1['started_at'])->setTimezone(config('app.timezone'))->format('H:i'));
        $this->assertSame('08:30', Carbon::parse($k1['finished_at'])->setTimezone(config('app.timezone'))->format('H:i'));
        $this->assertSame('07:40', Carbon::parse($k1['orders'][0]['completed_at'])->setTimezone(config('app.timezone'))->format('H:i'));

        $this->assertSame([15, 6, 19, null, null], array_column($k2['orders'], 'duration_minutes')); // two still on the way
        $this->assertNull($k2['finished_at']);
        $this->assertSame(40, $k2['total_minutes']); // so far: 09:10 → 09:50
    }

    public function test_distance_by_road_from_the_depot_and_back_with_a_fuel_estimate(): void
    {
        $d = $this->fixture['drivers'][0]['road_m'];
        $route = fn (array $stops) => array_sum(array_map(fn ($a, $b) => $d[$a][$b], [0, ...$stops], [...$stops, 0]));
        $k1 = $route([1, 2, 3, 4, 5]);
        $k2 = $route([6, 7, 8, 9, 10]);

        $driver = $this->report()['drivers'][0];
        $this->assertEqualsWithDelta($k1 / 1000, $driver['klotters'][0]['distance_km'], 0.05);
        $this->assertEqualsWithDelta($k2 / 1000, $driver['klotters'][1]['distance_km'], 0.05);
        $km = round(($k1 + $k2) / 1000, 1);
        $this->assertSame(['road', $km], [$driver['distance']['source'], $driver['distance']['km']]);
        $this->assertEqualsWithDelta($km / 40, $driver['distance']['litres'], 0.01);
        $this->assertEqualsWithDelta($km / 40 * 10000, $driver['distance']['fuel_cost'], 1);
        $this->assertEqualsWithDelta($km / 10, $driver['distance']['km_per_order'], 0.05);
    }

    public function test_the_order_the_stops_were_done_in_is_the_route_driven(): void
    {
        // Stop 5 delivered first in klotter 1: the ride goes depot → 5 → 1 → 2 → 3 → 4 → depot
        DeliveryOrder::whereKey($this->orders[4]->id)->update(['delivered_at' => '2026-12-08 07:35:00']);
        $d = $this->fixture['drivers'][0]['road_m'];
        $expected = ($d[0][5] + $d[5][1] + $d[1][2] + $d[2][3] + $d[3][4] + $d[4][0]) / 1000;
        $this->assertEqualsWithDelta($expected, $this->report()['drivers'][0]['klotters'][0]['distance_km'], 0.05);
    }

    public function test_the_gps_track_is_a_cross_check_without_glitches_or_standing_jitter(): void
    {
        $insert = fn (float $lat, float $lng, string $at, ?float $acc = 10) => DB::table('driver_locations')->insert([
            'driver_id' => $this->driver->id, 'merchant_id' => $this->merchant->id, 'latitude' => $lat, 'longitude' => $lng,
            'accuracy_m' => $acc, 'recorded_at' => "2026-12-08 {$at}", 'created_at' => "2026-12-08 {$at}"]);
        $insert(-6.8731, 107.8185, '07:31:00');
        $insert(-6.8731, 107.8185, '07:31:20');      // standing
        $insert(-6.8821, 107.8185, '07:34:00');      // ~1 km south
        $insert(-6.9821, 107.8185, '07:34:10');      // 11 km in 10 s: a glitch
        $insert(-6.8821, 107.8275, '07:37:00', 900); // inaccurate: left out
        $insert(-6.8911, 107.8185, '07:40:00');      // ~1 km further

        $gps = $this->report()['drivers'][0]['distance']['gps'];
        $this->assertEqualsWithDelta(2.0, $gps['km'], 0.1);
        $this->assertSame(5, $gps['points']);
        $this->assertGreaterThan(0, $gps['coverage_pct']);
        $this->assertLessThan(10, $gps['coverage_pct']); // a few minutes of a 2h20 shift: the app was mostly closed
    }

    public function test_without_the_routing_service_straight_lines_are_shown_as_such_and_the_fuel_settings_can_be_changed(): void
    {
        config(['services.heigit.key' => '']);
        $this->assertSame('straight', $this->report()['drivers'][0]['distance']['source']);

        $this->actingAs($this->owner)->patchJson('/api/v1/settings', ['fuel_km_per_litre' => 30.5, 'fuel_price_per_litre' => 12500])->assertOk();
        $this->assertSame(['km_per_litre' => 30.5, 'price_per_litre' => 12500], $this->report()['fuel']);
        $this->actingAs($this->owner)->patchJson('/api/v1/settings', ['fuel_km_per_litre' => 0])->assertStatus(422);
    }
}
