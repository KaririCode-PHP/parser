<?php

declare(strict_types=1);

// SPEC-004 §5.17 (P4.3) / KC-PERF-006:
// On a chain of D sequential CFG diamonds where each branch contributes a
// distinct lattice fact (`left` sets bit 2d, `right` sets bit 2d+1), the join
// node changes state TWICE (once when `left` arrives, once when `right` arrives).
//
// A LIFO (`array_pop`) worklist propagates the first partial join all the way
// down the remaining tail BEFORE processing `right`, causing repeated partial propagation (quadratic visits for this fixture).
// A FIFO worklist with an O(1) `$head++` cursor processes both branches of
// diamond d before descending into diamond d+1 — linear visits for this fixture; not a general worklist bound.
require __DIR__ . '/bench.php';

/**
 * Builds D sequential diamonds:
 *   entry(3d) -> left(3d+1) & right(3d+2) -> entry(3d+3)
 * Each branch node sets its own bit into the propagated bitset state.
 *
 * @return array{0: array<int, list<int>>, 1: array<int, int>}
 */
function buildDiamonds(int $d): array
{
    $adj  = [];
    $gen  = [];
    for ($i = 0; $i < $d; ++$i) {
        $e = $i * 3;
        $adj[$e]     = [$e + 1, $e + 2];
        $adj[$e + 1] = [$e + 3];
        $adj[$e + 2] = [$e + 3];
        $gen[$e]     = 0;
        $gen[$e + 1] = 1 << ($i * 2);
        $gen[$e + 2] = 1 << ($i * 2 + 1);
    }
    $adj[$d * 3] = [];
    $gen[$d * 3] = 0;

    return [$adj, $gen];
}

/**
 * @param array<int, list<int>> $adj
 * @param array<int, int>       $gen
 */
function solveLifo(array $adj, array $gen): array
{
    $state   = array_fill_keys(array_keys($adj), 0);
    $stack   = [0];
    $inQueue = [0 => true];
    $visits  = 0;

    while ($stack !== []) {
        $u = array_pop($stack);
        unset($inQueue[$u]);
        ++$visits;
        $out = $state[$u] | $gen[$u];
        foreach ($adj[$u] as $v) {
            $joined = $state[$v] | $out;
            if ($joined !== $state[$v] || ($visits === 1 && $state[$v] === 0)) {
                $state[$v] = $joined;
                if (!isset($inQueue[$v])) {
                    $stack[]     = $v;
                    $inQueue[$v] = true;
                }
            }
        }
    }

    return [$visits, $state];
}

/**
 * @param array<int, list<int>> $adj
 * @param array<int, int>       $gen
 */
function solveFifo(array $adj, array $gen): array
{
    $state   = array_fill_keys(array_keys($adj), 0);
    $queue   = [0];
    $head    = 0;
    $inQueue = [0 => true];
    $visits  = 0;

    while (isset($queue[$head])) {
        $u = $queue[$head];
        unset($queue[$head], $inQueue[$u]);
        ++$head;
        ++$visits;
        $out = $state[$u] | $gen[$u];
        foreach ($adj[$u] as $v) {
            $joined = $state[$v] | $out;
            if ($joined !== $state[$v] || ($visits === 1 && $state[$v] === 0)) {
                $state[$v] = $joined;
                if (!isset($inQueue[$v])) {
                    $queue[]     = $v;
                    $inQueue[$v] = true;
                }
            }
        }
    }

    return [$visits, $state];
}

environment();
printf("%-10s %14s %14s %10s\n", 'Diamonds D', 'LIFO visits', 'FIFO visits', 'Ratio');
foreach ([4, 8, 12, 14] as $d) {
    [$adj, $gen] = buildDiamonds($d);
    [$l, $ls] = solveLifo($adj, $gen);
    [$f, $fs] = solveFifo($adj, $gen);
    checkEqual($ls, $fs, 'identical fixed point');
    checkEqual($ls[3 * $d], (1 << (2 * $d)) - 1, 'all facts reach final join');
    checkEqual($l, intdiv(3 * $d * $d + 5 * $d + 2, 2), 'LIFO visit formula');
    checkEqual($f, 3 * $d + 1, 'FIFO visit formula');
    printf("%-10d %14d %14d %9.1fx\n", $d, $l, $f, $l / $f);
}
echo "\n";

[$adj12, $gen12] = buildDiamonds(12);
compare([
    'LIFO array_pop() worklist (D=12)' => static function () use ($adj12, $gen12): void {
        solveLifo($adj12, $gen12);
    },
    'FIFO $head++ worklist (D=12)' => static function () use ($adj12, $gen12): void {
        solveFifo($adj12, $gen12);
    },
], operationsPerCall: 1);
