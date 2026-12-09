<?php

declare(strict_types=1);

// PR #195 / KC-PERF-001: Copy-on-Write array separation when mutating an
// object property through an array element (`$items[$i]->pos = ...`) on a
// shared pass-by-value array (`refcount >= 2`).
//
// In Zend Engine, `ZEND_FETCH_DIM_W` separates the entire HashTable even when
// only mutating an object handle stored inside it! Reading the object handle
// via `ZEND_FETCH_DIM_R` (`$item = $items[$i]; $item->pos = ...`) avoids
// separating the array. With O(N) shared-array calls this removes O(N^2) copying. The fixed-size benchmark is illustrative, not a scaling proof.
require __DIR__ . '/bench.php';

final class Cell
{
    public function __construct(public int $pos) {}
}

/** @param list<Cell> $items */
function mutateViaDimW(array $items, int $index): void
{
    // Triggers ZEND_FETCH_DIM_W -> zend_array_dup() of all N elements!
    $items[$index]->pos = $index;
}

/** @param list<Cell> $items */
function mutateViaDimR(array $items, int $index): void
{
    // Uses ZEND_FETCH_DIM_R -> zero HashTable copy!
    $cell      = $items[$index];
    $cell->pos = $index;
}

$n = 4000;
/** @var list<Cell> $items */
$items = [];
for ($i = 0; $i < $n; ++$i) {
    $items[] = new Cell($i);
}

$test = [new Cell(-1), new Cell(-1)];
mutateViaDimW($test, 0);
mutateViaDimR($test, 1);
checkEqual(array_map(static fn(Cell $c): int => $c->pos, $test), [0, 1], 'mutations visible to caller');
environment();
printf("Array size N = %d shared across calls (refcount >= 2)\n\n", $n);
compare([
    'BEFORE: $items[$i]->pos = ... (CoW dup)' => static function () use ($items, $n): void {
        for ($i = 0; $i < 200; ++$i) {
            mutateViaDimW($items, $i % $n);
        }
    },
    'AFTER: $c = $items[$i]; $c->pos = ...' => static function () use ($items, $n): void {
        for ($i = 0; $i < 200; ++$i) {
            mutateViaDimR($items, $i % $n);
        }
    },
], operationsPerCall: 200);
