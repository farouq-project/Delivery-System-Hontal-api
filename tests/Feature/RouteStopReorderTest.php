<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RouteStopReorderTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;
    private User $driverUser;
    private Route $route;
    private RouteAssignment $assignment;
    /** @var RouteStop[] in their original order 1, 2, 3 */
    private array $stops = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant   = Merchant::factory()->create();
        $this->driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $this->merchant->id]);
        $driver = Driver::create([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'user_id' => $this->driverUser->id,
            'driver_name' => 'Driver A', 'phone' => '0800', 'vehicle_plate' => 'D 1 AB',
        ]);
        $this->route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id,
                                      'route_date' => today(), 'total_stops' => 3]);
        $this->assignment = RouteAssignment::create(['route_id' => $this->route->id, 'driver_id' => $driver->id, 'total_stops' => 3]);

        // Scores rise with the stop number, so ordering by score would show 3, 2, 1
        foreach ([10, 50, 90] as $i => $score) {
            $order = DeliveryOrder::factory()->create([
                'merchant_id' => $this->merchant->id, 'product_name' => 'Galon x1', 'status' => 'assigned',
                'driver_id' => $driver->id, 'requested_delivery_date' => today(), 'route_sequence' => $i + 1,
            ]);
            $this->stops[] = RouteStop::create([
                'route_id' => $this->route->id, 'route_assignment_id' => $this->assignment->id,
                'order_id' => $order->id, 'stop_sequence' => $i + 1, 'total_score' => $score,
            ]);
        }
    }

    private function dispatcher(?Merchant $merchant = null): User
    {
        return User::factory()->create(['role' => 'dispatcher', 'merchant_id' => ($merchant ?? $this->merchant)->id]);
    }

    private function reorderUrl(): string
    {
        return "/api/v1/routes/{$this->route->id}/assignments/{$this->assignment->id}/reorder";
    }

    private function sequences(): array
    {
        return array_map(fn($s) => RouteStop::find($s->id)->stop_sequence, $this->stops);
    }

    private function driverStopIds(): array
    {
        return array_column($this->actingAs($this->driverUser)->getJson('/api/v1/driver/today')->assertOk()->json('data.stops'), 'stop_id');
    }

    public function test_admin_reorders_a_drivers_stops_and_the_driver_follows_the_stop_numbers(): void
    {
        [$a, $b, $c] = $this->stops;
        // stop number, not score
        $this->assertSame([$a->id, $b->id, $c->id], $this->driverStopIds());

        $this->actingAs($this->dispatcher())
            ->postJson($this->reorderUrl(), ['stop_ids' => [$c->id, $a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.assignments.0.stops.0.id', $c->id);

        $this->assertSame([2, 3, 1], $this->sequences());
        $this->assertSame(1, DeliveryOrder::find($c->order_id)->route_sequence);
        $this->assertSame(3, DeliveryOrder::find($b->order_id)->route_sequence);
        $this->assertTrue(RouteStop::find($c->id)->is_manually_placed);

        $this->assertSame([$c->id, $a->id, $b->id], $this->driverStopIds());
    }

    public function test_the_owner_may_reorder_but_ops_may_not(): void
    {
        [$a, $b, $c] = $this->stops;

        // Not saved: the SQLite test schema's role CHECK predates merchant_ops and kasir (kasir is refused the same way)
        $ops = User::factory()->make(['id' => 9999, 'role' => 'merchant_ops', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($ops)
            ->postJson($this->reorderUrl(), ['stop_ids' => [$c->id, $b->id, $a->id]])
            ->assertForbidden();
        $this->assertSame([1, 2, 3], $this->sequences());

        $owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($owner)
            ->postJson($this->reorderUrl(), ['stop_ids' => [$c->id, $b->id, $a->id]])
            ->assertOk();
        $this->assertSame([3, 2, 1], $this->sequences());
    }

    public function test_a_stale_or_partial_list_is_rejected(): void
    {
        [$a, $b] = $this->stops;

        $this->actingAs($this->dispatcher())
            ->postJson($this->reorderUrl(), ['stop_ids' => [$b->id, $a->id]])
            ->assertStatus(409);

        $this->assertSame([1, 2, 3], $this->sequences());
    }

    public function test_a_locked_stop_keeps_its_place(): void
    {
        [$a, $b, $c] = $this->stops;
        $b->update(['is_locked' => true]);

        $this->actingAs($this->dispatcher())
            ->postJson($this->reorderUrl(), ['stop_ids' => [$b->id, $a->id, $c->id]])
            ->assertStatus(422);

        // swapping around it is fine
        $this->actingAs($this->dispatcher())
            ->postJson($this->reorderUrl(), ['stop_ids' => [$c->id, $b->id, $a->id]])
            ->assertOk();

        $this->assertSame([3, 2, 1], $this->sequences());
    }

    public function test_another_merchant_cannot_reorder(): void
    {
        [$a, $b, $c] = $this->stops;

        $this->actingAs($this->dispatcher(Merchant::factory()->create()))
            ->postJson($this->reorderUrl(), ['stop_ids' => [$c->id, $b->id, $a->id]])
            ->assertNotFound(); // the merchant scope hides the route from model binding

        $this->assertSame([1, 2, 3], $this->sequences());
    }

    public function test_moving_one_stop_by_new_sequence_no_longer_hits_the_unique_index(): void
    {
        [$a, $b, $c] = $this->stops;

        $this->actingAs($this->dispatcher())
            ->patchJson("/api/v1/routes/{$this->route->id}/stops/{$c->id}", ['new_sequence' => 1])
            ->assertOk();

        $this->assertSame([2, 3, 1], $this->sequences());
    }
}
