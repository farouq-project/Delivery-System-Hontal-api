<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteSequenceChange;
use App\Models\RouteStop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Optimise again" on one driver's stops, with a real day's route (anonymised): by road, only on
 * request, never moving what is done, locked or placed by hand, klotter by klotter, undoable.
 */
class RouteOptimiseAgainTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;
    private array $driverFixture;
    private Merchant $merchant;
    private User $owner;
    private Route $route;
    private RouteAssignment $assignment;
    /** @var list<RouteStop> stops 1..10 as driven that day */
    private array $stops = [];
    private int $matrixRequests = 0;
    private bool $serviceDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-08 07:30:00'));
        $this->fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/routing-two-drivers.json')), true);
        config(['services.heigit.key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.heigit.org/*' => fn (HttpRequest $r) => $this->matrix($r)]);

        $this->merchant = Merchant::factory()->create();
        [$lat, $lng] = $this->fixture['depot'];
        MerchantSetting::factory()->create(['merchant_id' => $this->merchant->id, 'depot_latitude' => $lat, 'depot_longitude' => $lng,
                                            'working_hours_start' => '07:00:00']);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id]);
    }

    /** The routing service's answer for the fixture's points (any of them, in any order) */
    private function matrix(HttpRequest $r)
    {
        $this->matrixRequests++;
        if ($this->serviceDown) {
            return Http::response(['error' => ['code' => 2003, 'message' => 'Quota exceeded']], 429);
        }
        $this->assertStringContainsString('/matrix/cycling-regular', $r->url());
        $points = array_merge([$this->fixture['depot']], $this->driverFixture['stops']);
        $index = array_map(function ($loc) use ($points) {
            foreach ($points as $k => $p) {
                if (abs($p[0] - $loc[1]) < 1e-6 && abs($p[1] - $loc[0]) < 1e-6) {
                    return $k;
                }
            }
            $this->fail('A point the fixture does not have: ' . json_encode($loc));
        }, $r['locations']);
        $rows = array_map(fn ($s) => array_map(fn ($t) => $this->driverFixture['road_m'][$index[$s]][$index[$t]], $r['destinations']), $r['sources']);
        return Http::response(['distances' => $rows]);
    }

    /** One driver's stops from the fixture, as assigned that morning (one klotter unless told) */
    private function driver(string $label = 'A', array $klotterOf = []): void
    {
        $this->driverFixture = collect($this->fixture['drivers'])->firstWhere('label', $label);
        $driver = Driver::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'driver_name' => "Driver {$label}",
                                  'phone' => '0800', 'vehicle_plate' => 'D 1 AB']);
        $this->route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'route_date' => today(), 'status' => 'active']);
        $this->assignment = RouteAssignment::create(['route_id' => $this->route->id, 'driver_id' => $driver->id, 'total_stops' => count($this->driverFixture['stops'])]);
        foreach ($this->driverFixture['stops'] as $k => [$lat, $lng]) {
            $order = DeliveryOrder::factory()->create([
                'merchant_id' => $this->merchant->id, 'product_name' => 'Telur x1', 'status' => 'assigned', 'driver_id' => $driver->id,
                'delivery_latitude' => $lat, 'delivery_longitude' => $lng, 'requested_delivery_date' => today(), 'route_sequence' => $k + 1,
                'assigned_at' => Carbon::parse('2026-12-08 07:20:00')->addMinutes($klotterOf[$k + 1] ?? 0),
            ]);
            $this->stops[] = RouteStop::create(['route_id' => $this->route->id, 'route_assignment_id' => $this->assignment->id,
                'order_id' => $order->id, 'stop_sequence' => $k + 1, 'total_score' => 200, 'is_manually_placed' => true]);
        }
    }

    private function url(): string
    {
        return "/api/v1/routes/{$this->route->id}/assignments/{$this->assignment->id}/optimise";
    }

    /** Stop numbers (1 = the first stop that day) in the order the driver now has them */
    private function order(): array
    {
        $number = collect($this->stops)->mapWithKeys(fn ($s, $k) => [$s->id => $k + 1]);
        return RouteStop::where('route_assignment_id', $this->assignment->id)->orderBy('stop_sequence')->pluck('id')->map(fn ($id) => $number[$id])->all();
    }

    public function test_a_preview_shows_before_and_after_by_road_and_changes_nothing(): void
    {
        $this->driver('A');
        $plan = $this->actingAs($this->owner)->postJson($this->url(), ['apply' => false])->assertOk()->json('data.plan');

        $this->assertSame('road', $plan['source']);
        $this->assertEqualsWithDelta(8200, $plan['before_m'], 100); // as driven that day
        $this->assertLessThanOrEqual(7100, $plan['after_m']);
        $this->assertSame(10, $plan['movable']);
        $this->assertSame(range(1, 10), $this->order()); // nothing written
        $this->assertSame(0, RouteSequenceChange::count());
    }

    public function test_applying_reorders_the_drivers_stops_and_undo_puts_them_back(): void
    {
        $this->driver('B');
        $response = $this->actingAs($this->owner)->postJson($this->url(), ['apply' => true])->assertOk();
        $change = $response->json('data.change');
        $this->assertLessThanOrEqual(11100, $change['after_m']); // 14.1 km as driven
        $this->assertNotSame(range(1, 10), $this->order());
        $optimised = $this->order();
        $this->assertSame($optimised, array_map(fn ($id) => collect($this->stops)->search(fn ($s) => $s->id === $id) + 1,
            RouteStop::where('route_assignment_id', $this->assignment->id)->orderBy('stop_sequence')->pluck('id')->all()));
        // The driver app follows the stop numbers; the order's own number too
        $first = RouteStop::where('route_assignment_id', $this->assignment->id)->orderBy('stop_sequence')->first();
        $this->assertSame(1, DeliveryOrder::find($first->order_id)->route_sequence);

        $this->actingAs($this->owner)->postJson("/api/v1/routes/{$this->route->id}/sequence-changes/{$change['id']}/undo")->assertOk();
        $this->assertSame(range(1, 10), $this->order());
        $this->assertNotNull(RouteSequenceChange::find($change['id'])->undone_at);
        $this->actingAs($this->owner)->postJson("/api/v1/routes/{$this->route->id}/sequence-changes/{$change['id']}/undo")->assertStatus(409);
    }

    public function test_done_in_progress_locked_and_hand_placed_stops_keep_their_place(): void
    {
        $this->driver('B');
        DeliveryOrder::whereKey($this->stops[0]->order_id)->update(['status' => 'delivered']);
        DeliveryOrder::whereKey($this->stops[1]->order_id)->update(['status' => 'in_progress']);
        $this->stops[5]->update(['is_locked' => true]);
        // An admin drags stop 9 to the end (number 10) on the live map
        $ids = collect($this->stops)->pluck('id')->all();
        $dragged = [...array_slice($ids, 0, 8), $ids[9], $ids[8]];
        $this->actingAs($this->owner)->postJson("/api/v1/routes/{$this->route->id}/assignments/{$this->assignment->id}/reorder", ['stop_ids' => $dragged])->assertOk();
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 10, 9], $this->order());

        $plan = $this->actingAs($this->owner)->postJson($this->url(), ['apply' => true])->assertOk()->json('data.plan');
        $order = $this->order();
        $this->assertSame([1, 2], array_slice($order, 0, 2));  // done and under way
        $this->assertSame(6, $order[5]);                     // locked
        $this->assertSame([10, 9], array_slice($order, 8));  // both placed by hand
        $this->assertSame(5, $plan['movable']);              // 3, 4, 5 before the locked stop; 7, 8 after it
        $this->assertEqualsCanonicalizing([3, 4, 5], array_slice($order, 2, 3));
        $this->assertEqualsCanonicalizing([7, 8], array_slice($order, 6, 2));
    }

    public function test_each_klotter_keeps_its_own_stops(): void
    {
        // Stops 1–5 loaded at 07:20, 6–10 at 07:21: a second load
        $this->driver('A', [6 => 1, 7 => 1, 8 => 1, 9 => 1, 10 => 1]);
        $this->actingAs($this->owner)->postJson($this->url(), ['apply' => true])->assertOk();
        $order = $this->order();
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5], array_slice($order, 0, 5));
        $this->assertEqualsCanonicalizing([6, 7, 8, 9, 10], array_slice($order, 5, 5));
    }

    public function test_a_promised_time_comes_before_a_shorter_road(): void
    {
        $this->driver('A');
        // Stop 3 (last on the shortest road) is promised by 07:40, ten minutes from now
        DeliveryOrder::whereKey($this->stops[2]->order_id)->update(['requested_delivery_end' => '07:40:00']);
        $this->actingAs($this->owner)->postJson($this->url(), ['apply' => true])->assertOk();
        $this->assertSame(3, $this->order()[0]);
    }

    public function test_the_list_changing_meanwhile_or_another_merchant_or_a_driver_is_refused(): void
    {
        $this->driver('A');
        $change = $this->actingAs($this->owner)->postJson($this->url(), ['apply' => true])->assertOk()->json('data.change');
        RouteStop::whereKey($this->stops[0]->id)->delete(); // the list changed: undo would be wrong
        $this->actingAs($this->owner)->postJson("/api/v1/routes/{$this->route->id}/sequence-changes/{$change['id']}/undo")->assertStatus(409);

        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($driverUser)->postJson($this->url(), ['apply' => true])->assertForbidden();
        $other = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => Merchant::factory()->create()->id]);
        $this->actingAs($other)->postJson($this->url(), ['apply' => true])->assertNotFound();
    }

    /** The fixture driver's stops as new orders, not routed yet */
    private function pendingOrders(string $label): void
    {
        $this->driverFixture = collect($this->fixture['drivers'])->firstWhere('label', $label);
        MerchantSetting::where('merchant_id', $this->merchant->id)->update(['routing_mode' => 'balanced']);
        foreach ($this->driverFixture['stops'] as [$lat, $lng]) {
            DeliveryOrder::factory()->create(['merchant_id' => $this->merchant->id, 'product_name' => 'Telur x1', 'status' => 'pending',
                'delivery_latitude' => $lat, 'delivery_longitude' => $lng, 'order_created_at' => '2026-12-08 06:30:00']);
        }
    }

    public function test_new_routes_are_ordered_by_road(): void
    {
        $this->pendingOrders('B'); // driven that day in an order 14.1 km long by road
        $route = $this->actingAs($this->owner)->postJson('/api/v1/routes/generate', ['route_date' => '2026-12-08'])->assertCreated()->json('data');
        $this->assertSame(1, $this->matrixRequests);
        $this->assertSame(10, $route['total_stops']);
        $this->assertLessThanOrEqual(11100, $route['total_distance_m']); // by road, as the best found in the investigation
    }

    public function test_route_generation_still_works_with_straight_lines_when_the_routing_service_fails(): void
    {
        $this->pendingOrders('B');
        $this->serviceDown = true;
        $route = $this->actingAs($this->owner)->postJson('/api/v1/routes/generate', ['route_date' => '2026-12-08'])->assertCreated()->json('data');
        $this->assertSame(10, $route['total_stops']);
        $this->assertLessThan(6000, $route['total_distance_m']); // straight lines: about a third of the road distance
    }

    public function test_without_the_routing_service_it_says_straight_lines_were_used(): void
    {
        $this->driver('A');
        config(['services.heigit.key' => '']);
        $plan = $this->actingAs($this->owner)->postJson($this->url(), ['apply' => false])->assertOk()->json('data.plan');
        $this->assertSame('straight', $plan['source']);
        $this->assertSame(0, $this->matrixRequests);
    }
}
