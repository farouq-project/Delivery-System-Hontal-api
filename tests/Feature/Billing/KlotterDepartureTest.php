<?php

namespace Tests\Feature\Billing;

use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\RouteStop;
use App\Models\User;
use App\Services\Billing\OrderFulfilment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/**
 * "Berangkat" with fictional merchants on 5% of every delivery order: set by the driver only (the "Berangkat" button for
 * the next klotter, or the first finished stop of a klotter), never by the admin; once departed the driver cannot be
 * taken back; "ambil di toko" only for an order without a driver that is not finished. The old rule is unchanged.
 */
class KlotterDepartureTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private function shop(bool $newRule = true): array
    {
        $merchant = Merchant::factory()->create();
        $owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $merchant->id]);
        if ($newRule) {
            $admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
            $this->actingAs($admin)->postJson("/api/v1/admin/billing/merchants/{$merchant->id}/agreements", ['model' => 'revenue_share', 'starts_on' => today()->toDateString()])->assertCreated();
        }
        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $merchant->id]);
        $driver = $this->driverFor($merchant, ['user_id' => $driverUser->id, 'driver_name' => 'Asep']);

        return [$merchant, $owner, $driverUser, $driver];
    }

    /** Orders given to the driver at $at (one klotter per minute) */
    private function klotter(Merchant $merchant, User $owner, int $driverId, string $at, int $n): array
    {
        $this->travelTo(CarbonImmutable::parse($at));
        $orders = [];
        for ($i = 0; $i < $n; $i++) {
            $o = $this->orderFor($merchant, ['requested_delivery_date' => today()->toDateString()]);
            $this->actingAs($owner)->postJson("/api/v1/orders/{$o->id}/assign", ['driver_id' => $driverId])->assertOk();
            $orders[] = $o->id;
        }

        return $orders;
    }

    private function statuses(array $ids): array
    {
        return array_map(fn ($id) => DeliveryOrder::withoutGlobalScopes()->find($id)->status, $ids);
    }

    public function test_berangkat_is_set_by_the_driver_per_klotter_or_by_the_first_finished_stop_never_by_the_admin(): void
    {
        [$merchant, $owner, $driverUser, $driver] = $this->shop();
        $first = $this->klotter($merchant, $owner, $driver->id, today()->toDateString() . ' 08:00:10', 2);
        $second = $this->klotter($merchant, $owner, $driver->id, today()->toDateString() . ' 09:15:30', 2);
        $this->travelTo(CarbonImmutable::parse(today()->toDateString() . ' 09:20:00'));
        $this->assertSame(['assigned', 'assigned', 'assigned', 'assigned'], $this->statuses([...$first, ...$second])); // assigning is not leaving

        // The driver taps "Berangkat": only the next klotter goes "Sedang diantar"
        $this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertOk()
            ->assertJsonPath('data.departure.enabled', true)->assertJsonPath('data.departure.next.order_ids', $first);
        $this->actingAs($driverUser)->postJson('/api/v1/driver/depart')->assertOk()->assertJsonPath('data.departed', 2);
        $this->assertSame(['in_progress', 'in_progress', 'assigned', 'assigned'], $this->statuses([...$first, ...$second]));
        $this->assertNotNull(DeliveryOrder::withoutGlobalScopes()->find($first[0])->picked_up_at);
        $this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertJsonPath('data.departure.next.order_ids', $second);

        // Without tapping: delivering the first stop of the second klotter means the driver left with it
        $stop = RouteStop::where('order_id', $second[0])->value('id');
        $this->actingAs($driverUser)->post("/api/v1/driver/stops/{$stop}/deliver", ['latitude' => -6.92, 'longitude' => 107.62], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['delivered', 'in_progress'], $this->statuses($second));
        $this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertJsonPath('data.departure.next', null);

        // Pengiriman lists orders on their way next to the assigned ones
        $listed = array_column($this->actingAs($owner)->getJson('/api/v1/orders?status=assigned,in_progress')->json('data'), 'id');
        $this->assertEqualsCanonicalizing([...$first, $second[1]], $listed);
    }

    public function test_the_driver_is_taken_back_only_before_berangkat_and_pickup_needs_an_order_without_a_driver(): void
    {
        [$merchant, $owner, $driverUser, $driver] = $this->shop();
        $other = $this->driverFor($merchant, ['driver_name' => 'Budi']);
        [$a, $b] = $this->klotter($merchant, $owner, $driver->id, today()->toDateString() . ' 08:00:00', 2);
        $free = $this->orderFor($merchant, ['requested_delivery_date' => today()->toDateString()]);

        // No driver: can be marked "ambil di toko"
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$free->id}/fulfilment", ['fulfilment' => 'pickup'])->assertOk();

        // The driver left: the driver cannot be taken back in any way, nor the order changed
        $this->actingAs($driverUser)->postJson('/api/v1/driver/depart')->assertOk();
        $this->actingAs($owner)->postJson("/api/v1/orders/{$a}/unassign")->assertStatus(422);
        $this->assertStringContainsString(OrderFulfilment::MSG_DEPARTED,
            $this->actingAs($owner)->postJson('/api/v1/orders/bulk-unassign', ['order_ids' => [$a, $b]])->assertStatus(422)->json('message'));
        $this->actingAs($owner)->postJson("/api/v1/orders/{$a}/assign", ['driver_id' => $other->id])->assertStatus(422);
        $route = RouteStop::where('order_id', $a)->value('route_id');
        $this->actingAs($owner)->postJson("/api/v1/routes/{$route}/reset")->assertStatus(422);
        $stop = RouteStop::where('order_id', $b)->value('id');
        $this->actingAs($owner)->deleteJson("/api/v1/routes/{$route}/stops/{$stop}")->assertStatus(422);
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$a}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422)
            ->assertJsonFragment(['fulfilment' => [OrderFulfilment::MSG_DEPARTED]]);
        $this->actingAs($owner)->getJson("/api/v1/orders/{$a}/fulfilment")->assertJsonPath('data.pickup_lock', 'departed')->assertJsonPath('data.can_release_driver', false);
        $this->assertSame([$driver->id, $driver->id], [DeliveryOrder::find($a)->driver_id, DeliveryOrder::find($b)->driver_id]);

        // Delivered: never changed
        $deliveredStop = RouteStop::where('order_id', $a)->value('id');
        $this->actingAs($driverUser)->post("/api/v1/driver/stops/{$deliveredStop}/deliver", [], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$a}/fulfilment", ['fulfilment' => 'pickup'])->assertStatus(422)
            ->assertJsonFragment(['fulfilment' => [OrderFulfilment::MSG_FINISHED]]);
    }

    public function test_the_old_rule_keeps_working_as_before(): void
    {
        [$merchant, $owner, $driverUser, $driver] = $this->shop(newRule: false);
        [$a, $b] = $this->klotter($merchant, $owner, $driver->id, today()->toDateString() . ' 08:00:00', 2);

        $this->actingAs($driverUser)->getJson('/api/v1/driver/today')->assertOk()->assertJsonPath('data.departure.enabled', false);
        $this->actingAs($driverUser)->postJson('/api/v1/driver/depart')->assertStatus(422);
        $stop = RouteStop::where('order_id', $a)->value('id');
        $this->actingAs($driverUser)->post("/api/v1/driver/stops/{$stop}/deliver", [], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['delivered', 'assigned'], $this->statuses([$a, $b])); // nothing goes "Sedang diantar" by itself
        $this->actingAs($owner)->postJson('/api/v1/orders/bulk-unassign', ['order_ids' => [$b]])->assertOk();
        $this->assertNull(DeliveryOrder::find($b)->driver_id);
    }
}
