<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\NotifyOrderStatus;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\Scopes\MerchantScope;
use App\Models\WaMessage;
use App\Services\OrderService;
use App\Services\WhatsApp\AssignmentEta;
use App\Services\WhatsApp\OrderNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppAssignmentEtaTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    // Due north of each other, 0.04° (≈ 4.45 km, × 1.3 road factor ≈ 17.3 min at 20 km/h) apart
    private const DRIVER = [-6.90, 107.60];
    private const FIRST  = [-6.86, 107.60];
    private const TARGET = [-6.82, 107.60];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
    }

    private function driverAt(Merchant $merchant, array $point, $lastSeen = null): Driver
    {
        return $this->driverFor($merchant, ['current_lat' => $point[0], 'current_lng' => $point[1], 'last_seen' => $lastSeen ?? now()]);
    }

    private function at(Merchant $merchant, array $point, array $extra = []): DeliveryOrder
    {
        return $this->orderFor($merchant, ['delivery_latitude' => $point[0], 'delivery_longitude' => $point[1]] + $extra);
    }

    /** Puts the orders on the driver's route for today, in the given order. */
    private function route(Merchant $merchant, Driver $driver, array $orders): void
    {
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'route_date' => today()]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);
        foreach ($orders as $i => $order) {
            RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'order_id' => $order->id, 'stop_sequence' => $i + 1]);
        }
    }

    private function sentEta(): string
    {
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'assigned')->sole();
        return $message->payload['template']['components'][0]['parameters'][2]['text'];
    }

    public function test_the_eta_follows_the_drivers_route_through_the_earlier_stops(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['avg_speed_kmh' => 20, 'stop_minutes' => 3]);
        $driver = $this->driverAt($merchant, self::DRIVER);
        $done   = $this->at($merchant, [-7.50, 108.50], ['status' => 'delivered', 'driver_id' => $driver->id]); // far away, but already delivered
        $first  = $this->at($merchant, self::FIRST, ['status' => 'assigned', 'driver_id' => $driver->id]);
        $target = $this->at($merchant, self::TARGET);
        $this->route($merchant, $driver, [$done, $first, $target]);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($target, 'assigned', $owner, ['driver_id' => $driver->id]);

        // 17.3 + 17.3 minutes of driving + 3 minutes at the first stop = 37.7 → 40 (not 2 stops × 12 minutes)
        $this->assertSame('40', $this->sentEta());
    }

    public function test_the_merchants_speed_and_handover_minutes_are_used(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['avg_speed_kmh' => 40, 'stop_minutes' => 10]);
        $driver = $this->driverAt($merchant, self::DRIVER);
        $first  = $this->at($merchant, self::FIRST, ['status' => 'assigned', 'driver_id' => $driver->id]);
        $target = $this->at($merchant, self::TARGET, ['driver_id' => $driver->id]);
        $this->route($merchant, $driver, [$first, $target]);

        // 8.7 + 8.7 + 10 = 27.3 → 25
        $this->assertSame(25, app(AssignmentEta::class)->minutes($target, \App\Models\TenantWaSetting::forMerchant($merchant->id)));
    }

    public function test_a_stale_driver_position_uses_the_merchants_fallback(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp(['eta_fallback_minutes' => 45]);
        $driver = $this->driverAt($merchant, self::DRIVER, now()->subMinutes(30));
        $target = $this->at($merchant, self::TARGET);
        $this->fakeGraphOk();

        app(OrderService::class)->transition($target, 'assigned', $owner, ['driver_id' => $driver->id]);

        $this->assertSame('45', $this->sentEta());
    }

    public function test_an_order_off_the_route_is_estimated_only_when_it_is_the_drivers_one_open_order(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['eta_fallback_minutes' => 60]);
        $settings = \App\Models\TenantWaSetting::forMerchant($merchant->id);
        $driver = $this->driverAt($merchant, self::DRIVER);
        $target = $this->at($merchant, self::TARGET, ['status' => 'assigned', 'driver_id' => $driver->id]);

        $this->assertSame(35, app(AssignmentEta::class)->minutes($target, $settings)); // 34.7, straight there

        $this->at($merchant, self::FIRST, ['status' => 'assigned', 'driver_id' => $driver->id]); // order unknown now
        $this->assertSame(60, app(AssignmentEta::class)->minutes($target, $settings));
    }

    public function test_an_earlier_stop_without_coordinates_uses_the_fallback(): void
    {
        [$merchant] = $this->merchantWithWhatsApp(['eta_fallback_minutes' => 30]);
        $driver = $this->driverAt($merchant, self::DRIVER);
        $first  = $this->orderFor($merchant, ['status' => 'assigned', 'driver_id' => $driver->id, 'delivery_latitude' => null, 'delivery_longitude' => null]);
        $target = $this->at($merchant, self::TARGET, ['driver_id' => $driver->id]);
        $this->route($merchant, $driver, [$first, $target]);

        $this->assertSame(30, app(AssignmentEta::class)->minutes($target, \App\Models\TenantWaSetting::forMerchant($merchant->id)));
    }

    public function test_estimates_are_rounded_to_the_nearest_five_minutes(): void
    {
        $this->assertSame(10, AssignmentEta::roundToFive(12.4));
        $this->assertSame(15, AssignmentEta::roundToFive(12.6));
        $this->assertSame(5, AssignmentEta::roundToFive(1));
        $this->assertSame(60, AssignmentEta::roundToFive(60));
    }

    public function test_the_message_is_built_when_the_queued_job_runs(): void
    {
        // The orders page assigns first and adds the route stop right after; the job sees both
        [$merchant, $owner] = $this->merchantWithWhatsApp(['stop_minutes' => 3]);
        $driver = $this->driverAt($merchant, self::DRIVER);
        $first  = $this->at($merchant, self::FIRST, ['status' => 'assigned', 'driver_id' => $driver->id]);
        $target = $this->at($merchant, self::TARGET);
        Queue::fake();

        app(OrderService::class)->transition($target, 'assigned', $owner, ['driver_id' => $driver->id]);
        Queue::assertPushed(NotifyOrderStatus::class, fn ($job) => $job->orderId === $target->id && $job->status === 'assigned');
        $this->assertSame(0, WaMessage::withoutGlobalScope(MerchantScope::class)->count());

        $this->route($merchant, $driver, [$first, $target]);
        (new NotifyOrderStatus($target->id, 'assigned'))->handle(app(OrderNotifier::class));

        $this->assertSame('40', $this->sentEta());
    }

    public function test_a_status_changed_before_the_job_ran_sends_nothing(): void
    {
        [$merchant, $owner] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant);
        Queue::fake();

        app(OrderService::class)->transition($order, 'assigned', $owner);
        app(OrderService::class)->transition($order, 'pending', $owner);
        (new NotifyOrderStatus($order->id, 'assigned'))->handle(app(OrderNotifier::class));

        $skipped = WaMessage::withoutGlobalScope(MerchantScope::class)->sole(); // logged, never sent
        $this->assertSame(['assigned', 'skipped', null], [$skipped->event, $skipped->status, $skipped->dedupe_key]);
        $this->assertStringContainsString('no longer assigned', $skipped->error_message);
    }

    public function test_the_notify_job_uses_the_whatsapp_queue_after_commit(): void
    {
        config(['whatsapp.queue_connection' => 'database']);
        $job = new NotifyOrderStatus(1, 'assigned');

        $this->assertSame('database', $job->connection);
        $this->assertSame('whatsapp', $job->queue);
        $this->assertTrue($job->afterCommit);
    }
}
