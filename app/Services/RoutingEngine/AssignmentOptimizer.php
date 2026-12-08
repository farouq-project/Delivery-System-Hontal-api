<?php

namespace App\Services\RoutingEngine;

use App\Models\DeliveryOrder;
use App\Models\MerchantSetting;
use App\Models\Route;
use App\Models\RouteAssignment;
use App\Models\RouteSequenceChange;
use App\Models\RouteStop;
use App\Models\User;
use App\Services\RoutingEngine\Optimization\PathOptimizer;
use App\Services\RoutingEngine\Preprocessing\RoadMatrix;
use App\Services\RoutingEngine\Scheduling\TimeWindowClassifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Optimise again" for one driver: the shortest order by road for the stops not done yet, only
 * when an admin asks for it, shown with the distance before and after, and undoable.
 *
 * What never moves: delivered, failed and in-progress stops, locked stops, and stops an admin
 * moved by hand on the live map. Each klotter (one load: the orders dispatched in the same
 * minute, as the driver app groups them) keeps its own stops and starts at the depot. Higher-
 * priority stops stay ahead of lower ones (as when routes are generated), and a promised
 * delivery time counts: arriving late weighs like a detour of 500 m per minute.
 */
class AssignmentOptimizer
{
    private const SERVICE_MIN = 5;          // minutes at each stop, as the engine's ETAs
    private const LATE_M_PER_MIN = 500;
    private const OPEN = ['pending', 'assigned'];

    public function __construct(
        private readonly RoadMatrix $roads,
        private readonly PathOptimizer $paths,
        private readonly TimeWindowClassifier $tiers,
    ) {}

    /**
     * @return array{before: list<int>, after: list<int>, before_m: int, after_m: int, before_min: int, after_min: int,
     *               kept: int, movable: int, moved: int, source: string}
     */
    public function plan(RouteAssignment $assignment): array
    {
        $stops = RouteStop::where('route_assignment_id', $assignment->id)->with('order')->orderBy('stop_sequence')->get()->values();
        $route = Route::withoutGlobalScopes()->findOrFail($assignment->route_id);
        $settings = MerchantSetting::where('merchant_id', $route->merchant_id)->first();
        if (!$settings || $settings->depot_latitude === null || $settings->depot_longitude === null) {
            throw new \RuntimeException('Set the depot location in Settings → Operational first.');
        }

        // Matrix: 0 = depot, then every stop with a location
        $points = [['lat' => $settings->depot_latitude, 'lng' => $settings->depot_longitude]];
        $index = [];
        foreach ($stops as $stop) {
            if ($stop->order?->delivery_latitude && $stop->order->delivery_longitude) {
                $index[$stop->id] = count($points);
                $points[] = ['lat' => $stop->order->delivery_latitude, 'lng' => $stop->order->delivery_longitude];
            }
        }
        ['matrix' => $matrix, 'source' => $source] = $this->roads->build($points);
        $metres = array_map(fn ($row) => array_map(fn ($c) => (float) $c['distance_m'], $row), $matrix);
        $minutes = array_map(fn ($row) => array_map(fn ($c) => (float) $c['duration_min'], $row), $matrix);

        $pinned = RouteSequenceChange::withoutGlobalScopes()->where('route_assignment_id', $assignment->id)->where('kind', 'manual')
            ->pluck('moved_stop_ids')->flatten()->map(fn ($id) => (int) $id)->flip();
        $fixed = fn (RouteStop $s) => !in_array($s->order?->status, self::OPEN, true) || $s->is_locked || isset($pinned[$s->id]) || !isset($index[$s->id]);
        $tier = $this->tiers->classify($stops->mapWithKeys(fn (RouteStop $s) => [$s->id => ['total_score' => (float) $s->total_score]])->all());
        $start = $this->startTime($route, $settings);

        $after = $stops->pluck('id')->all();
        $movable = 0;
        foreach ($this->klotters($stops) as $klotter) {
            // Runs of stops that may move, between the ones that stay; each keeps its places in the list
            $run = [];
            $anchor = 0; // the depot, or the last stop that stays
            foreach ([...$klotter, null] as $entry) {
                if ($entry !== null && !$fixed($entry[1])) {
                    $run[] = $entry;
                    continue;
                }
                if ($run) {
                    $movable += count($run);
                    $end = $entry !== null && isset($index[$entry[1]->id]) ? $index[$entry[1]->id] : null;
                    $order = $this->orderRun($run, $anchor, $end, $index, $metres, $minutes, $tier, $start);
                    foreach (array_column($run, 0) as $k => $position) {
                        $after[$position] = $order[$k];
                    }
                    $run = [];
                }
                if ($entry !== null && isset($index[$entry[1]->id])) {
                    $anchor = $index[$entry[1]->id];
                }
            }
        }

        $before = $stops->pluck('id')->all();
        [$beforeM, $beforeMin] = $this->length($before, $stops, $index, $metres, $minutes);
        [$afterM, $afterMin] = $this->length($after, $stops, $index, $metres, $minutes);
        return [
            'before' => $before, 'after' => $after, 'before_m' => (int) round($beforeM), 'after_m' => (int) round($afterM),
            'before_min' => (int) round($beforeMin), 'after_min' => (int) round($afterMin),
            'kept' => $stops->count() - $movable, 'movable' => $movable,
            'moved' => count(array_filter($after, fn ($id, $k) => $id !== $before[$k], ARRAY_FILTER_USE_BOTH)), 'source' => $source,
        ];
    }

    /** Applies a plan, when the driver's list is still the one it was made from */
    public function apply(RouteAssignment $assignment, array $plan, ?User $user): RouteSequenceChange
    {
        return DB::transaction(function () use ($assignment, $plan, $user) {
            $this->write($assignment, $plan['before'], $plan['after']);
            $route = Route::withoutGlobalScopes()->findOrFail($assignment->route_id);
            $assignment->update(['total_distance_m' => $plan['after_m']]);
            return RouteSequenceChange::create([
                'merchant_id' => $route->merchant_id, 'route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'user_id' => $user?->id,
                'kind' => 'optimise', 'before_stop_ids' => $plan['before'], 'after_stop_ids' => $plan['after'],
                'moved_stop_ids' => array_values(array_filter($plan['after'], fn ($id, $k) => $id !== $plan['before'][$k], ARRAY_FILTER_USE_BOTH)),
                'before_m' => $plan['before_m'], 'after_m' => $plan['after_m'], 'before_min' => $plan['before_min'], 'after_min' => $plan['after_min'],
                'distance_source' => $plan['source'],
            ]);
        });
    }

    /** Puts the stops back as they were before "Optimise again", when nothing changed since */
    public function undo(RouteSequenceChange $change, ?User $user): void
    {
        if ($change->kind !== 'optimise' || $change->undone_at) {
            throw new RouteChangedException('This change cannot be undone.');
        }
        DB::transaction(function () use ($change, $user) {
            $assignment = RouteAssignment::findOrFail($change->route_assignment_id);
            $this->write($assignment, array_map('intval', $change->after_stop_ids), array_map('intval', $change->before_stop_ids));
            $assignment->update(['total_distance_m' => $change->before_m]);
            $change->update(['undone_at' => now(), 'undone_by' => $user?->id]);
        });
    }

    /** A person's drag on the live map: those stops keep their place when optimised again */
    public static function recordManual(RouteAssignment $assignment, array $before, array $after, ?User $user): void
    {
        $moved = array_values(array_filter($after, fn ($id, $k) => $id !== ($before[$k] ?? null), ARRAY_FILTER_USE_BOTH));
        if (!$moved) {
            return;
        }
        $route = Route::withoutGlobalScopes()->findOrFail($assignment->route_id);
        RouteSequenceChange::create([
            'merchant_id' => $route->merchant_id, 'route_id' => $route->id, 'route_assignment_id' => $assignment->id, 'user_id' => $user?->id,
            'kind' => 'manual', 'before_stop_ids' => $before, 'after_stop_ids' => $after, 'moved_stop_ids' => $moved,
        ]);
    }

    /** New stop numbers (the unique stop numbers are moved out of the way first), when the list is still $expected */
    private function write(RouteAssignment $assignment, array $expected, array $order): void
    {
        $stops = RouteStop::where('route_assignment_id', $assignment->id)->lockForUpdate()->orderBy('stop_sequence')->get(['id', 'order_id', 'stop_sequence']);
        if ($stops->pluck('id')->map(fn ($id) => (int) $id)->all() !== array_map('intval', $expected)) {
            throw new RouteChangedException('The driver’s stops changed in the meantime. Refresh and try again.');
        }
        $byId = $stops->keyBy('id');
        $offset = (int) $stops->max('stop_sequence') + count($order) + 1;
        RouteStop::where('route_assignment_id', $assignment->id)->increment('stop_sequence', $offset);
        foreach (array_values($order) as $k => $id) {
            RouteStop::where('id', $id)->update(['stop_sequence' => $k + 1]);
            DeliveryOrder::withoutGlobalScopes()->where('id', $byId[$id]->order_id)->update(['route_sequence' => $k + 1]);
        }
    }

    /**
     * The best order for one run of stops: from $start, ending before $end (or open), higher
     * priority first; returns stop ids.
     *
     * @param list<array{0: int, 1: RouteStop}> $run
     */
    private function orderRun(array $run, int $start, ?int $end, array $index, array $metres, array $minutes, array $tier, Carbon $at): array
    {
        $groups = collect($run)->groupBy(fn ($e) => [TimeWindowClassifier::HIGH => 0, TimeWindowClassifier::NORMAL => 1][$tier[$e[1]->id] ?? ''] ?? 2)
            ->sortKeys()->values();
        $stopAt = collect($run)->mapWithKeys(fn ($e) => [$index[$e[1]->id] => $e[1]])->all();
        $order = [];
        foreach ($groups as $g => $group) {
            $nodes = $group->map(fn ($e) => $index[$e[1]->id])->values()->all();
            $penalty = $this->latePenalty($stopAt, $start, $minutes, $at);
            $best = $this->paths->improve($start, $nodes, $metres, $g === $groups->count() - 1 ? $end : null, $penalty);
            foreach ($best as $node) {
                $order[] = $stopAt[$node]->id;
            }
            $start = end($best);
        }
        return $order;
    }

    /** Minutes late for promised times, as metres; null when no stop has one */
    private function latePenalty(array $stopAt, int $start, array $minutes, Carbon $at): ?callable
    {
        $deadlines = [];
        foreach ($stopAt as $node => $stop) {
            if ($end = $stop->order?->requested_delivery_end) {
                $deadlines[$node] = $at->copy()->setTimeFromTimeString((string) $end);
            }
        }
        if (!$deadlines) {
            return null;
        }
        return function (array $order) use ($deadlines, $start, $minutes, $at) {
            $late = 0.0;
            $clock = $at->copy();
            $prev = $start;
            foreach ($order as $node) {
                $clock->addSeconds((int) round(($minutes[$prev][$node] + self::SERVICE_MIN) * 60));
                if (isset($deadlines[$node]) && $clock->gt($deadlines[$node])) {
                    $late += abs($deadlines[$node]->diffInSeconds($clock)) / 60;
                }
                $prev = $node;
            }
            return $late * self::LATE_M_PER_MIN;
        };
    }

    /**
     * Klotters in list order: [[position, stop], …] per dispatch minute.
     *
     * @return list<list<array{0: int, 1: RouteStop}>>
     */
    private function klotters(Collection $stops): array
    {
        $groups = [];
        foreach ($stops as $position => $stop) {
            $groups[$stop->order?->assigned_at?->format('Y-m-d H:i') ?? '-'][] = [$position, $stop];
        }
        return array_values($groups);
    }

    /** Metres and riding minutes of a list: each klotter from the depot, stop after stop */
    private function length(array $order, Collection $stops, array $index, array $metres, array $minutes): array
    {
        $byId = $stops->keyBy('id');
        $prev = [];
        $m = $min = 0.0;
        foreach ($order as $id) {
            $stop = $byId[$id];
            if (!isset($index[$id])) {
                continue;
            }
            $klotter = $stop->order?->assigned_at?->format('Y-m-d H:i') ?? '-';
            $from = $prev[$klotter] ?? 0;
            $m += $metres[$from][$index[$id]];
            $min += $minutes[$from][$index[$id]];
            $prev[$klotter] = $index[$id];
        }
        return [$m, $min];
    }

    /** When the driver sets off: now, or the working day's start when that is later (today's route) */
    private function startTime(Route $route, MerchantSetting $settings): Carbon
    {
        $start = Carbon::parse($route->route_date->format('Y-m-d') . ' ' . ($settings->working_hours_start ?? '07:00:00'));
        return $route->route_date->isToday() ? $start->max(now()) : $start;
    }
}
