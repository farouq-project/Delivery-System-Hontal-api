<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Driver;
use App\Models\Merchant;
use App\Models\MerchantSetting;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrackingPredictionTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00:00', 'Asia/Jakarta'));

        $this->merchant = Merchant::factory()->create(['timezone' => 'Asia/Jakarta']);
        MerchantSetting::factory()->create([
            'merchant_id'             => $this->merchant->id,
            'public_tracking_enabled' => true,
            'tracking_expiry_hours'   => 48,
            'working_hours_start'     => '07:00:00',
        ]);
    }

    private function order(array $extra = []): DeliveryOrder
    {
        return DeliveryOrder::factory()->create(array_merge([
            'merchant_id'             => $this->merchant->id,
            'product_name'            => 'Galon x1',
            'status'                  => 'pending',
            'order_created_at'        => now()->subMinutes(30),
            'requested_delivery_date' => today(),
        ], $extra));
    }

    /** A delivered order that took $minutes from order to delivery, two days ago. */
    private function history(int $minutes, ?Customer $customer = null): void
    {
        $created = now()->subDays(2)->setTime(8, 0);
        $this->order([
            'customer_id'      => $customer?->id,
            'status'           => 'delivered',
            'order_created_at' => $created,
            'delivered_at'     => (clone $created)->addMinutes($minutes),
        ]);
    }

    private function track(DeliveryOrder $order): array
    {
        return $this->getJson("/api/v1/track/{$order->ulid}")->assertOk()->json('data');
    }

    private function assertTime(string $expected, ?string $iso): void
    {
        $this->assertNotNull($iso);
        $this->assertSame($expected, CarbonImmutable::parse($iso)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
    }

    /** @param string[] $statuses one stop per status, in stop-number order */
    private function route(string $date, array $statuses): array
    {
        $driver = Driver::create([
            'ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id,
            'driver_name' => 'Driver A', 'phone' => '0800', 'vehicle_plate' => 'D 1 AB',
        ]);
        $route      = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $this->merchant->id, 'route_date' => $date]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);

        $orders = [];
        foreach ($statuses as $i => $status) {
            $orders[] = $order = $this->order(['status' => $status, 'driver_id' => $driver->id, 'requested_delivery_date' => $date]);
            RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id,
                               'order_id' => $order->id, 'stop_sequence' => $i + 1]);
        }
        return $orders;
    }

    public function test_an_order_on_a_drivers_route_counts_the_undelivered_stops_before_it(): void
    {
        $orders = $this->route('2026-11-26', ['delivered', 'assigned', 'in_progress', 'assigned', 'assigned']);

        $data = $this->track($orders[3]);

        $this->assertSame('route', $data['prediction_source']);
        $this->assertSame(2, $data['stops_before']);
        // 10:00 + 3 stops × 12 minutes (no history yet, so the default pace)
        $this->assertTime('2026-11-26 10:36', $data['predicted_delivery_time']);
    }

    public function test_the_pace_is_learned_from_real_gaps_not_batch_taps(): void
    {
        $orders = $this->route('2026-11-26', ['assigned']);
        $driverId = $orders[0]->driver_id;

        // Yesterday: 35 stops 20 minutes apart, then 10 marked delivered in the same second
        $t = now()->subDay()->setTime(8, 0);
        foreach (range(1, 35) as $_) {
            $this->order(['status' => 'delivered', 'driver_id' => $driverId, 'delivered_at' => $t = (clone $t)->addMinutes(20)]);
        }
        foreach (range(1, 10) as $_) {
            $this->order(['status' => 'delivered', 'driver_id' => $driverId, 'delivered_at' => $t]);
        }

        $this->assertTime('2026-11-26 10:20', $this->track($orders[0])['predicted_delivery_time']);
    }

    public function test_a_route_for_a_later_day_starts_at_working_hours(): void
    {
        $orders = $this->route('2026-11-27', ['assigned', 'assigned']);

        $data = $this->track($orders[1]);

        $this->assertSame(1, $data['stops_before']);
        $this->assertTime('2026-11-27 07:24', $data['predicted_delivery_time']);
    }

    public function test_an_unrouted_order_uses_the_customers_median_and_ignores_late_status_updates(): void
    {
        $customer = Customer::factory()->create(['merchant_id' => $this->merchant->id]);
        foreach ([110, 120, 130, 30 * 60] as $minutes) {   // the 30-hour one was marked delivered late
            $this->history($minutes, $customer);
        }

        $data = $this->track($this->order(['customer_id' => $customer->id]));

        $this->assertSame('customer_history', $data['prediction_source']);
        $this->assertNull($data['stops_before']);
        $this->assertTime('2026-11-26 11:30', $data['predicted_delivery_time']); // 09:30 + 2 h
    }

    public function test_without_customer_history_it_uses_the_merchants_median(): void
    {
        foreach ([170, 180, 190] as $minutes) {
            $this->history($minutes);
        }

        $data = $this->track($this->order());

        $this->assertSame('merchant_average', $data['prediction_source']);
        $this->assertTime('2026-11-26 12:30', $data['predicted_delivery_time']); // 09:30 + 3 h
    }

    public function test_an_advance_order_counts_from_the_start_of_the_requested_day(): void
    {
        foreach ([170, 180, 190] as $minutes) {
            $this->history($minutes);
        }

        $data = $this->track($this->order(['requested_delivery_date' => '2026-11-28']));

        $this->assertTime('2026-11-28 10:00', $data['predicted_delivery_time']); // 07:00 + 3 h
    }

    public function test_no_time_is_given_once_the_usual_time_has_passed(): void
    {
        foreach ([110, 120, 130] as $minutes) {
            $this->history($minutes);
        }

        $data = $this->track($this->order(['order_created_at' => now()->subHours(5)]));

        $this->assertNull($data['predicted_delivery_time']);
        $this->assertNull($data['prediction_source']);
    }

    public function test_no_prediction_without_history(): void
    {
        $this->assertNull($this->track($this->order())['predicted_delivery_time']);
    }

    public function test_no_prediction_for_delivered_orders(): void
    {
        foreach ([110, 120, 130] as $minutes) {
            $this->history($minutes);
        }

        $data = $this->track($this->order(['status' => 'delivered', 'delivered_at' => now()->subMinutes(5)]));

        $this->assertNull($data['predicted_delivery_time']);
    }
}
