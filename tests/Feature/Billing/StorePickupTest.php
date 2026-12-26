<?php

namespace Tests\Feature\Billing;

use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantFeature;
use App\Models\MerchantSetting;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaMessage;
use App\Services\Billing\OrderFulfilment;
use App\Services\OrderService;
use App\Services\WhatsApp\OrderNotifier;
use App\Services\WhatsApp\TrackingAutoReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/**
 * Store pickups ("Ambil di toko") with fictional merchants: POS without an address, never routed, assigned or shown in
 * the driver app, taken off a driver's route when an order is changed to pickup, and never a WhatsApp delivery message.
 */
class StorePickupTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private function merchantOnTheNewRule(): array
    {
        $merchant = Merchant::factory()->create();
        $owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $merchant->id]);
        $admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
        $this->actingAs($admin)->postJson("/api/v1/admin/billing/merchants/{$merchant->id}/agreements",
            ['model' => 'revenue_share', 'starts_on' => today()->toDateString()])->assertCreated(); // a draft is enough

        return [$merchant, $owner];
    }

    private function route(Merchant $merchant, int $stops): array
    {
        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $merchant->id]);
        $driver = $this->driverFor($merchant, ['user_id' => $driverUser->id]);
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'route_date' => today(), 'total_stops' => $stops]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id, 'total_stops' => $stops]);
        $orders = [];
        for ($i = 1; $i <= $stops; $i++) {
            $orders[] = $o = $this->orderFor($merchant, ['status' => 'assigned', 'driver_id' => $driver->id, 'requested_delivery_date' => today(), 'route_sequence' => $i]);
            RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'order_id' => $o->id, 'stop_sequence' => $i]);
        }

        return [$route, $driver, $driverUser, $orders];
    }

    public function test_pos_never_creates_a_store_pickup_and_always_needs_the_address(): void
    {
        [$merchant, $owner] = $this->merchantOnTheNewRule();
        foreach (['pos', 'inventory'] as $feature) {
            MerchantFeature::create(['merchant_id' => $merchant->id, 'feature' => $feature, 'is_enabled' => true]);
        }
        $unit = $this->actingAs($owner)->postJson('/api/v1/inventory/products', ['name' => 'Telur 1 kg', 'sku' => 'EGG-1',
            'units' => [['unit_label' => 'kg', 'conversion_to_base' => 1, 'selling_price' => 30000, 'is_default' => true]]])->assertCreated()->json('data.units.0.id');
        $sale = ['type' => 'delivery', 'items' => [['product_unit_id' => $unit, 'qty' => 1]], 'payment_method' => 'transfer', 'customer_name' => 'Ibu Demo',
            'fulfilment' => 'pickup'];

        $this->actingAs($owner)->postJson('/api/v1/pos/transactions', $sale)->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $orderId = $this->actingAs($owner)->postJson('/api/v1/pos/transactions', $sale + ['delivery_address' => 'Jl. Contoh 2, Bandung',
            'delivery_latitude' => -6.92, 'delivery_longitude' => 107.62])->assertCreated()->json('data.delivery_order_id');
        $this->assertSame('delivery', DeliveryOrder::withoutGlobalScopes()->find($orderId)->fulfilment);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('order_fulfilment_changes')->count());
    }

    public function test_store_pickups_are_never_routed_or_assigned_but_stay_in_the_orders_list(): void
    {
        $merchant = Merchant::factory()->create();
        MerchantSetting::factory()->create(['merchant_id' => $merchant->id, 'depot_latitude' => -6.9175, 'depot_longitude' => 107.6191, 'routing_mode' => 'economy']);
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $merchant->id]);
        $driver = $this->driverFor($merchant);
        $pickup = $this->orderFor($merchant, ['fulfilment' => 'pickup', 'delivery_latitude' => -6.92, 'delivery_longitude' => 107.62]);

        $this->actingAs($dispatcher)->postJson('/api/v1/routes/generate', ['route_date' => today()->toDateString()])->assertStatus(422); // nothing to route
        $delivery = [$this->orderFor($merchant, ['delivery_latitude' => -6.93, 'delivery_longitude' => 107.63]),
            $this->orderFor($merchant, ['delivery_latitude' => -6.94, 'delivery_longitude' => 107.64])];
        $this->actingAs($dispatcher)->postJson('/api/v1/routes/generate', ['route_date' => today()->toDateString()])->assertCreated();
        $this->assertEqualsCanonicalizing(collect($delivery)->pluck('id')->all(), RouteStop::pluck('order_id')->all());

        $this->actingAs($dispatcher)->postJson("/api/v1/orders/{$pickup->id}/assign", ['driver_id' => $driver->id])->assertStatus(422);
        $this->actingAs($dispatcher)->postJson('/api/v1/routes/assign-order', ['order_id' => $pickup->id, 'driver_id' => $driver->id])->assertStatus(422);
        $this->actingAs($dispatcher)->postJson('/api/v1/orders/bulk-assign', ['order_ids' => [$pickup->id], 'driver_id' => $driver->id])->assertStatus(422);
        $this->assertSame(['pending', null], [$pickup->fresh()->status, $pickup->fresh()->driver_id]);

        // Pengiriman (Dispatch) lists delivered orders only; Pesanan lists everything with the label
        $this->assertNotContains($pickup->id, array_column($this->actingAs($dispatcher)->getJson('/api/v1/orders?status=pending&fulfilment=delivery')->json('data'), 'id'));
        $row = collect($this->actingAs($dispatcher)->getJson('/api/v1/orders')->json('data'))->firstWhere('id', $pickup->id);
        $this->assertSame('pickup', $row['fulfilment']);
    }

    public function test_an_order_with_a_driver_must_be_taken_back_first_then_it_leaves_the_route_and_the_later_stops_move_up(): void
    {
        [$merchant, $owner] = $this->merchantOnTheNewRule();
        [$route, , $driverUser, [$first, $second, $third]] = $this->route($merchant, 3);

        // Given to a driver: refused, also through the API directly
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$second->id}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422)
            ->assertJsonFragment(['fulfilment' => [OrderFulfilment::MSG_HAS_DRIVER]]);
        $this->actingAs($owner)->getJson("/api/v1/orders/{$second->id}/fulfilment")->assertJsonPath('data.pickup_lock', 'driver')
            ->assertJsonPath('data.can_release_driver', true);

        // Taken back with the existing "Lepas driver": out of the route, the later stops move up; then it can be changed
        $this->actingAs($owner)->postJson("/api/v1/orders/{$second->id}/unassign")->assertOk();
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$second->id}/fulfilment", ['fulfilment' => 'pickup'])->assertOk()
            ->assertJsonPath('data.fulfilment', 'pickup')->assertJsonPath('data.has_driver', false)
            ->assertJsonPath('data.history.0.previous_driver', 'Asep');

        $second = $second->fresh();
        $this->assertSame(['pending', null, null], [$second->status, $second->driver_id, $second->route_sequence]);
        $this->assertNull(RouteStop::where('order_id', $second->id)->first());
        $this->assertSame([1, 2], RouteStop::orderBy('stop_sequence')->pluck('stop_sequence')->all());
        $this->assertSame([$first->id, $third->id], RouteStop::orderBy('stop_sequence')->pluck('order_id')->all());
        $this->assertSame([1, 2], [$first->fresh()->route_sequence, $third->fresh()->route_sequence]);
        $this->assertSame(2, $route->fresh()->total_stops);
        $this->assertSame([$first->id, $third->id], array_column($this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertOk()->json('data.stops'), 'order_id'));

        // A delivered order cannot be changed any more
        $first->forceFill(['status' => 'delivered', 'delivered_at' => now()])->save();
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$first->id}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422)
            ->assertJsonFragment(['fulfilment' => [OrderFulfilment::MSG_FINISHED]]);
        $this->assertSame(['delivery', 1], [$first->fresh()->fulfilment, RouteStop::where('order_id', $first->id)->value('stop_sequence')]);
    }

    public function test_a_store_pickup_never_gets_a_whatsapp_delivery_message(): void
    {
        $this->bootWhatsApp();
        [$merchant, $owner] = $this->merchantWithWhatsApp(['notify_assigned' => false]);
        $this->fakeGraphOk();
        $messages = fn () => WaMessage::withoutGlobalScope(MerchantScope::class)->orderBy('id')->get();

        // Control: a delivered order is notified as usual
        $delivered = $this->orderFor($merchant, ['status' => 'in_progress']);
        app(OrderService::class)->transition($delivered, 'delivered', $owner);
        $this->assertSame([[$delivered->id, 'delivered']], $messages()->map(fn ($m) => [$m->order_id, $m->event])->all());

        // A pickup marked as finished, or as failed: nothing
        $pickup = $this->orderFor($merchant, ['fulfilment' => 'pickup']);
        app(OrderService::class)->transition($pickup, 'delivered', $owner);
        $failed = $this->orderFor($merchant, ['fulfilment' => 'pickup', 'status' => 'in_progress']);
        app(OrderService::class)->transition($failed, 'failed', $owner, ['reason' => 'Tidak diambil']);

        // An order on its way changed to pickup: it leaves the route, and finishing it sends nothing either
        [, , , [$onTheWay]] = $this->route($merchant, 1);
        $onTheWay->forceFill(['customer_phone' => '0812-0000-9999'])->save();
        $this->actingAs($owner)->postJson("/api/v1/orders/{$onTheWay->id}/unassign")->assertOk();
        app(OrderFulfilment::class)->change($onTheWay->fresh(), 'pickup', $owner);
        app(OrderService::class)->transition($onTheWay->fresh(), 'delivered', $owner);

        $this->assertCount(1, $messages());
        Http::assertSentCount(1);
        // "arriving soon", a skipped log and the "where is my order?" reply leave pickups out as well
        $this->assertNull(app(OrderNotifier::class)->notify($pickup->fresh(), 'arriving', ['eta_minutes' => 5]));
        $this->assertNull(app(OrderNotifier::class)->skip($pickup->fresh(), 'delivered', 'test'));
        $assignedPickup = $this->orderFor($merchant, ['fulfilment' => 'pickup', 'status' => 'assigned', 'customer_phone' => '0812-0000-7777']);
        $this->assertCount(0, TrackingAutoReply::ordersOnTheWay($merchant->id, '6281200007777'));
        $assignedPickup->forceFill(['fulfilment' => 'delivery'])->save();
        $this->assertCount(1, TrackingAutoReply::ordersOnTheWay($merchant->id, '6281200007777'));
    }
}
