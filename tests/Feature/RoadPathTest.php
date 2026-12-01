<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RoadPathTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.heigit.org/openrouteservice/v2/directions/driving-car';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.heigit.key' => 'test-key', 'services.heigit.directions_url' => self::URL]);
    }

    private function user(): User
    {
        return User::factory()->create(['role' => 'dispatcher', 'merchant_id' => Merchant::factory()->create()->id]);
    }

    private function fakeRoute(string $geometry = 'abc', int $distance = 1500)
    {
        Http::fake([self::URL => Http::response([
            'routes' => [['geometry' => $geometry, 'summary' => ['distance' => $distance, 'duration' => 300]]],
        ])]);
    }

    /** n points along a line, as [lat, lng] */
    private function points(int $n): array
    {
        return array_map(fn ($i) => [-6.86 + $i * 0.001, 107.48 + $i * 0.001], range(0, $n - 1));
    }

    private function roadPaths(array $paths)
    {
        return $this->actingAs($this->user())->postJson('/api/v1/routes/road-paths', ['paths' => $paths]);
    }

    public function test_it_returns_the_road_path_and_sends_lng_lat_with_the_key(): void
    {
        $this->fakeRoute('_p~iF~ps|U_ulLnnqC');

        $this->roadPaths([$this->points(3)])
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('data.0.polylines', ['_p~iF~ps|U_ulLnnqC'])
            ->assertJsonPath('data.0.distance_m', 1500);

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'test-key')
            && $r['coordinates'][0] === [107.48, -6.86]
            && count($r['coordinates']) === 3
            && $r['instructions'] === false);
    }

    public function test_the_same_points_are_fetched_once(): void
    {
        $this->fakeRoute();
        $path = $this->points(4);

        $this->roadPaths([$path])->assertOk();
        $this->roadPaths([$path])->assertOk()->assertJsonPath('data.0.polylines', ['abc']);

        Http::assertSentCount(1);
    }

    public function test_the_default_profile_is_cycling_and_changing_it_fetches_again(): void
    {
        $defaults = require base_path('config/services.php');
        $this->assertStringEndsWith('/directions/cycling-regular', $defaults['heigit']['directions_url']);

        Http::fake(['*' => Http::response(['routes' => [['geometry' => 'abc', 'summary' => ['distance' => 1, 'duration' => 1]]]])]);
        $path = $this->points(3);

        $this->roadPaths([$path])->assertOk();
        config(['services.heigit.directions_url' => 'https://api.heigit.org/openrouteservice/v2/directions/foot-walking']);
        $this->roadPaths([$path])->assertOk();

        Http::assertSentCount(2);
    }

    public function test_long_routes_are_split_into_pieces_that_share_a_point(): void
    {
        $this->fakeRoute();

        $this->roadPaths([$this->points(60)])->assertOk()->assertJsonCount(2, 'data.0.polylines')->assertJsonPath('data.0.distance_m', 3000);

        $sent = [];
        Http::assertSent(function (Request $r) use (&$sent) { $sent[] = $r['coordinates']; return true; });
        $this->assertCount(50, $sent[0]);
        $this->assertCount(11, $sent[1]);
        $this->assertSame(end($sent[0]), $sent[1][0]);
    }

    public function test_a_failure_gives_null_and_is_not_retried_at_once(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 2010, 'message' => 'no routable point']], 404)]);
        $path = $this->points(3);

        $this->roadPaths([$path])->assertOk()->assertJsonPath('data.0', null);
        $this->roadPaths([$path])->assertOk()->assertJsonPath('data.0', null);

        Http::assertSentCount(1);
    }

    public function test_hitting_the_quota_pauses_all_requests(): void
    {
        Http::fake([self::URL => Http::response(['error' => 'Rate limit exceeded'], 429)]);

        $this->roadPaths([$this->points(3)])->assertJsonPath('data.0', null);
        $this->roadPaths([$this->points(5)])->assertJsonPath('data.0', null);   // different path, still paused

        Http::assertSentCount(1);
    }

    public function test_without_a_key_nothing_is_sent_and_the_map_draws_straight_lines(): void
    {
        config(['services.heigit.key' => '']);
        Http::fake();

        $this->roadPaths([$this->points(3)])->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('data.0', null);

        Http::assertNothingSent();
    }

    public function test_repeated_points_are_merged_and_a_single_point_needs_no_request(): void
    {
        $this->fakeRoute();

        $this->roadPaths([[[-6.86, 107.48], [-6.86, 107.48]]])->assertOk()->assertJsonPath('data.0', null);
        Http::assertNothingSent();
    }

    public function test_input_is_validated_and_login_is_required(): void
    {
        $this->postJson('/api/v1/routes/road-paths', ['paths' => [$this->points(2)]])->assertUnauthorized();

        $this->roadPaths([[[-100, 107.48], [-6.86, 107.48]]])->assertStatus(422);
        $this->roadPaths([$this->points(151)])->assertStatus(422);
    }
}
