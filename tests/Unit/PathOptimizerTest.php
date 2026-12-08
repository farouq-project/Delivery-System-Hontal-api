<?php

namespace Tests\Unit;

use App\Services\RoutingEngine\Optimization\PathOptimizer;
use PHPUnit\Framework\TestCase;

/** The stop order by road on two real routes (anonymised), and the rules every move keeps */
class PathOptimizerTest extends TestCase
{
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/routing-two-drivers.json'), true);
    }

    private function length(array $order, array $d, int $start = 0, ?int $end = null): float
    {
        $total = 0.0;
        $prev = $start;
        foreach ($order as $node) {
            $total += $d[$prev][$node];
            $prev = $node;
        }
        return $total + ($end !== null ? $d[$prev][$end] : 0);
    }

    public function test_both_real_routes_get_shorter_by_road(): void
    {
        // Driven that day: A 8.2 km, B 14.1 km by road; the best found in the investigation: 7.1 and 11.1 km
        foreach ($this->fixture()['drivers'] as $driver) {
            $d = $driver['road_m'];
            $current = range(1, count($driver['stops']));
            $best = (new PathOptimizer())->improve(0, $current, $d);
            sort($current);
            $sorted = $best;
            sort($sorted);
            $this->assertSame($current, $sorted, 'every stop once');
            $this->assertLessThanOrEqual(['A' => 7100, 'B' => 11100][$driver['label']], $this->length($best, $d), $driver['label']);
        }
    }

    public function test_it_is_never_longer_than_the_current_order_and_keeps_a_fixed_end(): void
    {
        $d = $this->fixture()['drivers'][1]['road_m'];
        $nodes = [3, 4, 5, 6, 7];
        $best = (new PathOptimizer())->improve(2, $nodes, $d, 8);
        $this->assertLessThanOrEqual($this->length($nodes, $d, 2, 8), $this->length($best, $d, 2, 8));
        $this->assertNotContains(8, $best);
        $this->assertNotContains(2, $best);
    }

    public function test_one_way_distances_are_measured_in_the_direction_driven(): void
    {
        // 0 → 1 → 2 is short only one way round; the reverse costs 10 km per leg
        $d = [[0, 100, 900], [900, 0, 100], [100, 10000, 0]];
        $this->assertSame([1, 2], (new PathOptimizer())->improve(0, [2, 1], $d));
    }

    public function test_an_extra_cost_such_as_being_late_can_outweigh_distance(): void
    {
        // Stop 3 is farthest but must come first: lateness costs more than the detour
        $d = [[0, 100, 200, 900], [100, 0, 100, 800], [200, 100, 0, 700], [900, 800, 700, 0]];
        $late = fn (array $order) => $order[0] === 3 ? 0.0 : 100000.0;
        $this->assertSame([1, 2, 3], (new PathOptimizer())->improve(0, [3, 2, 1], $d));
        $this->assertSame(3, (new PathOptimizer())->improve(0, [1, 2, 3], $d, null, $late)[0]);
    }
}
