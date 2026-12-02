<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteStop;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaMessage;
use App\Services\WhatsApp\ArrivalWatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppArrivalTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private const STOP = [-6.9145, 107.6640];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWhatsApp();
        Cache::flush();
    }

    /** A driver on today's route with the given order as their next stop; position $metersNorth of it. */
    private function scenario(array $settings = [], int $metersNorth = 1000): array
    {
        [$merchant] = $this->merchantWithWhatsApp(['notify_assigned' => false] + $settings);
        $driverUser = User::factory()->create(['role' => 'driver', 'merchant_id' => $merchant->id]);
        $driver = $this->driverFor($merchant, [
            'user_id' => $driverUser->id, 'status' => 'delivering',
            'current_lat' => self::STOP[0] + $metersNorth / 111_320, 'current_lng' => self::STOP[1],
        ]);
        $route = Route::create(['ulid' => (string) Str::ulid(), 'merchant_id' => $merchant->id, 'route_date' => today()]);
        $assignment = RouteAssignment::create(['route_id' => $route->id, 'driver_id' => $driver->id]);
        $order = $this->orderFor($merchant, ['status' => 'assigned', 'driver_id' => $driver->id,
            'delivery_latitude' => self::STOP[0], 'delivery_longitude' => self::STOP[1]]);
        RouteStop::create(['route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'order_id' => $order->id, 'stop_sequence' => 1]);
        return [$merchant, $driver, $order, $driverUser];
    }

    private function arriving()
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('event', 'arriving')->get();
    }

    public function test_a_driver_within_the_eta_minutes_triggers_one_message(): void
    {
        [, $driver] = $this->scenario([], 1000); // 1 km × 1.3 at 20 km/h ≈ 3.9 min
        $this->fakeGraphOk();

        app(ArrivalWatcher::class)->check($driver->id);
        app(ArrivalWatcher::class)->check($driver->id);

        $this->assertCount(1, $this->arriving());
        Http::assertSent(fn (Request $r) => $r['template']['name'] === 'hontal_segera_tiba'
            && $r['template']['components'][0]['parameters'][1]['text'] === '4');
    }

    public function test_a_driver_further_away_triggers_nothing(): void
    {
        [, $driver] = $this->scenario([], 5000); // ≈ 19.5 min
        Http::fake();

        app(ArrivalWatcher::class)->check($driver->id);

        Http::assertNothingSent();
        $this->assertCount(0, $this->arriving());
    }

    public function test_the_merchants_average_speed_is_used(): void
    {
        [, $driver] = $this->scenario(['avg_speed_kmh' => 60], 3000); // 3 km × 1.3 at 60 km/h ≈ 3.9 min
        $this->fakeGraphOk();

        app(ArrivalWatcher::class)->check($driver->id);

        $this->assertCount(1, $this->arriving());
    }

    public function test_the_driver_location_endpoint_runs_the_check(): void
    {
        [, , , $driverUser] = $this->scenario([], 600);
        $this->fakeGraphOk();

        $this->actingAs($driverUser)
            ->patchJson('/api/v1/driver/location', ['latitude' => self::STOP[0] + 600 / 111_320, 'longitude' => self::STOP[1]])
            ->assertOk();

        $this->assertCount(1, $this->arriving());
    }

    public function test_location_updates_queue_nothing_when_arriving_is_switched_off(): void
    {
        [$merchant, , , $driverUser] = $this->scenario(['notify_arriving' => false], 300);
        Http::fake();

        $this->actingAs($driverUser)
            ->patchJson('/api/v1/driver/location', ['latitude' => self::STOP[0], 'longitude' => self::STOP[1]])
            ->assertOk();

        Http::assertNothingSent();
        $this->assertCount(0, $this->arriving());
        $this->assertFalse(TenantWaSetting::forMerchant($merchant->id)->allows('arriving'));
    }

    public function test_minutes_estimate(): void
    {
        $this->assertEqualsWithDelta(3.9, ArrivalWatcher::minutes([0, 0], [1000 / 111_195, 0], 20), 0.05);
    }
}
