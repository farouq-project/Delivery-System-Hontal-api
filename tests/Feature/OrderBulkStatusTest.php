<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\OrderStatusHistory;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderBulkStatusTest extends TestCase
{
    use RefreshDatabase;

    private function dispatcher(Merchant $merchant): User
    {
        return User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
    }

    public function test_it_updates_many_orders_in_one_request_and_skips_unchanged_ones(): void
    {
        $merchant = Merchant::factory()->create();
        $orders   = DeliveryOrder::factory()->count(3)->create(['product_name' => 'Galon x1', 'merchant_id' => $merchant->id, 'status' => 'pending']);
        $already  = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $merchant->id, 'status' => 'cancelled']);

        $this->actingAs($this->dispatcher($merchant))
            ->postJson('/api/v1/orders/bulk-status', [
                'order_ids' => [...$orders->pluck('id')->all(), $already->id],
                'status'    => 'cancelled',
                'reason'    => 'Customer cancelled',
            ])
            ->assertOk()
            ->assertJsonPath('data.updated', 3)
            ->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('data.failed', []);

        foreach ($orders as $order) {
            $this->assertSame('cancelled', $order->fresh()->status);
            $this->assertSame('Customer cancelled', $order->fresh()->cancellation_reason);
        }
        // one history row per changed order, none for the skipped one
        $this->assertSame(3, OrderStatusHistory::where('to_status', 'cancelled')->count());
    }

    public function test_it_never_touches_another_merchants_orders(): void
    {
        $mine   = Merchant::factory()->create();
        $theirs = Merchant::factory()->create();
        $own    = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $mine->id, 'status' => 'pending']);
        $other  = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $theirs->id, 'status' => 'pending']);

        $this->actingAs($this->dispatcher($mine))
            ->postJson('/api/v1/orders/bulk-status', ['order_ids' => [$own->id, $other->id], 'status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.not_found', 1);

        $this->assertSame('delivered', $own->fresh()->status);
        $this->assertNotNull($own->fresh()->delivered_at);
        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_resetting_to_pending_removes_route_stops_like_the_single_endpoint(): void
    {
        $merchant = Merchant::factory()->create();
        $driver   = Driver::create([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id,
            'driver_name' => 'Driver A', 'phone' => '0800', 'vehicle_plate' => 'D 1 AB',
        ]);
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id,
                                'route_date' => today(), 'total_stops' => 2]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);

        $first  = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $merchant->id, 'status' => 'assigned',
                                                    'driver_id' => $driver->id, 'assigned_at' => now()]);
        $second = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $merchant->id, 'status' => 'assigned',
                                                    'driver_id' => $driver->id, 'assigned_at' => now()]);
        foreach ([$first, $second] as $i => $order) {
            RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id,
                               'order_id' => $order->id, 'stop_sequence' => $i + 1]);
        }

        $this->actingAs($this->dispatcher($merchant))
            ->postJson('/api/v1/orders/bulk-status', ['order_ids' => [$first->id], 'status' => 'pending'])
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $first->refresh();
        $this->assertSame('pending', $first->status);
        $this->assertNull($first->driver_id);
        $this->assertNull($first->assigned_at);
        $this->assertNull(RouteStop::where('order_id', $first->id)->first());
        // the remaining stop moves up one place and the route count drops
        $this->assertSame(1, RouteStop::where('order_id', $second->id)->value('stop_sequence'));
        $this->assertSame(1, $route->fresh()->total_stops);
    }

    public function test_it_rejects_more_than_200_orders_per_request(): void
    {
        $merchant = Merchant::factory()->create();

        $this->actingAs($this->dispatcher($merchant))
            ->postJson('/api/v1/orders/bulk-status', ['order_ids' => range(1, 201), 'status' => 'delivered'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('order_ids');
    }

    public function test_drivers_cannot_use_the_bulk_endpoint(): void
    {
        $merchant = Merchant::factory()->create();
        $order    = DeliveryOrder::factory()->create(['product_name' => 'Galon x1', 'merchant_id' => $merchant->id]);
        $driver   = User::factory()->create(['role' => 'driver', 'merchant_id' => $merchant->id]);

        $this->actingAs($driver)
            ->postJson('/api/v1/orders/bulk-status', ['order_ids' => [$order->id], 'status' => 'delivered'])
            ->assertForbidden();

        $this->assertSame('pending', $order->fresh()->status);
    }
}
