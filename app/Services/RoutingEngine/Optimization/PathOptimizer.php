<?php

namespace App\Services\RoutingEngine\Optimization;

/**
 * The shortest order to visit stops from a start point: nearest neighbour, then 2-opt (reverse a
 * stretch) and Or-opt (move one to three stops elsewhere) until nothing gets shorter. Works on
 * road distances, which are not the same both ways (one-way streets, gates), so every move is
 * measured in the direction it is driven.
 *
 * The path may have to end at a given point (the next stop that cannot move). An extra cost
 * (e.g. minutes late for a promised time) can be added; it is then checked for every move.
 * The result is never longer than the order it started from.
 */
class PathOptimizer
{
    private const MAX_MOVES = 5000;
    private const EPSILON = 0.5;
    /** Above this many stops the extra cost is left out (every move would be measured in full) */
    private const PENALTY_MAX_STOPS = 80;

    /** @var array<int, array<int, float>> */
    private array $d = [];
    private int $start = 0;
    private ?int $end = null;
    /** @var (callable(list<int>): float)|null */
    private $penalty = null;

    /**
     * @param int $start matrix index of the start point
     * @param list<int> $nodes matrix indexes of the stops, in the current order
     * @param array<int, array<int, float>> $distance metres, [from][to]
     * @param int|null $end matrix index the path must end at, or null (ends at the last stop)
     * @param (callable(list<int>): float)|null $penalty extra cost of an order, in metres
     * @return list<int>
     */
    public function improve(int $start, array $nodes, array $distance, ?int $end = null, ?callable $penalty = null): array
    {
        $nodes = array_values($nodes);
        if (count($nodes) < 2) {
            return $nodes;
        }
        [$this->d, $this->start, $this->end] = [$distance, $start, $end];
        $this->penalty = count($nodes) <= self::PENALTY_MAX_STOPS ? $penalty : null;

        $best = $nodes;
        foreach ([$nodes, $this->nearestNeighbour($nodes)] as $first) {
            $candidate = $this->localSearch($first);
            if ($this->cost($candidate) < $this->cost($best) - self::EPSILON) {
                $best = $candidate;
            }
        }
        return $best;
    }

    /** Length in metres (plus the extra cost) of visiting $order from the start */
    public function cost(array $order): float
    {
        return $this->length($order) + ($this->penalty ? ($this->penalty)($order) : 0.0);
    }

    private function length(array $order): float
    {
        $total = 0.0;
        $prev = $this->start;
        foreach ($order as $node) {
            $total += $this->d[$prev][$node];
            $prev = $node;
        }
        return $total + ($this->end !== null ? $this->d[$prev][$this->end] : 0.0);
    }

    private function nearestNeighbour(array $nodes): array
    {
        $order = [];
        $prev = $this->start;
        $left = $nodes;
        while ($left) {
            $bestKey = array_key_first($left);
            foreach ($left as $key => $node) {
                if ($this->d[$prev][$node] < $this->d[$prev][$left[$bestKey]]) {
                    $bestKey = $key;
                }
            }
            $prev = $order[] = $left[$bestKey];
            unset($left[$bestKey]);
        }
        return $order;
    }

    private function localSearch(array $order): array
    {
        for ($moves = 0; $moves < self::MAX_MOVES; $moves++) {
            $next = $this->twoOpt($order) ?? $this->orOpt($order);
            if ($next === null) {
                break;
            }
            $order = $next;
        }
        return $order;
    }

    /** The first reversal of a stretch [i..j] that shortens the path, or null */
    private function twoOpt(array $o): ?array
    {
        $n = count($o);
        for ($i = 0; $i < $n - 1; $i++) {
            $prev = $i === 0 ? $this->start : $o[$i - 1];
            $forward = $backward = 0.0; // the stretch's own length, driven forwards and backwards
            for ($j = $i + 1; $j < $n; $j++) {
                $forward += $this->d[$o[$j - 1]][$o[$j]];
                $backward += $this->d[$o[$j]][$o[$j - 1]];
                $next = $j + 1 < $n ? $o[$j + 1] : $this->end;
                $before = $this->d[$prev][$o[$i]] + $forward + ($next !== null ? $this->d[$o[$j]][$next] : 0.0);
                $after = $this->d[$prev][$o[$j]] + $backward + ($next !== null ? $this->d[$o[$i]][$next] : 0.0);
                if ($this->penalty || $after < $before - self::EPSILON) {
                    $candidate = $o;
                    array_splice($candidate, $i, $j - $i + 1, array_reverse(array_slice($o, $i, $j - $i + 1)));
                    if ($this->accept($o, $candidate)) {
                        return $candidate;
                    }
                }
            }
        }
        return null;
    }

    /** The first move of one to three stops (either way round) to another place that shortens the path, or null */
    private function orOpt(array $o): ?array
    {
        $n = count($o);
        for ($len = 1; $len <= min(3, $n - 1); $len++) {
            for ($i = 0; $i + $len <= $n; $i++) {
                $segment = array_slice($o, $i, $len);
                $prev = $i === 0 ? $this->start : $o[$i - 1];
                $next = $i + $len < $n ? $o[$i + $len] : $this->end;
                $first = $segment[0];
                $last = $segment[$len - 1];
                $removed = $this->d[$prev][$first] + ($next !== null ? $this->d[$last][$next] - $this->d[$prev][$next] : 0.0);
                $forward = $backward = 0.0;
                for ($k = 1; $k < $len; $k++) {
                    $forward += $this->d[$segment[$k - 1]][$segment[$k]];
                    $backward += $this->d[$segment[$k]][$segment[$k - 1]];
                }
                $rest = $o;
                array_splice($rest, $i, $len);
                $m = count($rest);
                for ($k = 0; $k <= $m; $k++) {
                    if ($k === $i) {
                        continue; // its own place
                    }
                    $a = $k === 0 ? $this->start : $rest[$k - 1];
                    $b = $k < $m ? $rest[$k] : $this->end;
                    foreach ([false, true] as $reversed) {
                        if ($reversed && $len === 1) {
                            continue;
                        }
                        [$head, $tail, $inside] = $reversed ? [$last, $first, $backward - $forward] : [$first, $last, 0.0];
                        $added = $this->d[$a][$head] + ($b !== null ? $this->d[$tail][$b] - $this->d[$a][$b] : 0.0) + $inside;
                        if ($this->penalty || $added < $removed - self::EPSILON) {
                            $candidate = $rest;
                            array_splice($candidate, $k, 0, $reversed ? array_reverse($segment) : $segment);
                            if ($this->accept($o, $candidate)) {
                                return $candidate;
                            }
                        }
                    }
                }
            }
        }
        return null;
    }

    /** Shorter (the caller measured it); with an extra cost, cheaper overall */
    private function accept(array $old, array $new): bool
    {
        return $this->penalty === null || $this->cost($new) < $this->cost($old) - self::EPSILON;
    }
}
