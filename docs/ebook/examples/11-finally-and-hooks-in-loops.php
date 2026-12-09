<?php

declare(strict_types=1);

// ADR-022 / PR #197 / KC-PERF-016: `try / finally` (`ZEND_FAST_CALL`) and
// PHP 8.4 property hooks inside hot loops interrupt Tracing JIT trace
// formation in selected profiles. Replacing simple `try / finally` cleanup with `try / catch`
// and hoisting hook reads out of hot loops can help in measured cases, subject to exception and side-effect contracts.
//
// Run under Tracing JIT with --isolated:
//   taskset -c 0 php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M 11-finally-and-hooks-in-loops.php --isolated
require __DIR__ . '/bench.php';

final class CounterWithFinally
{
    public int $depth = 0;

    public function step(int $x): int
    {
        ++$this->depth;
        try {
            if ($x < 0) { throw new RuntimeException('negative'); }
            return $x + 1;
        } finally {
            --$this->depth;
        }
    }
}

final class CounterWithCatch
{
    public int $depth = 0;

    public function step(int $x): int
    {
        ++$this->depth;
        try {
            if ($x < 0) { throw new RuntimeException('negative'); }
            $res = $x + 1;
        } catch (Throwable $e) {
            --$this->depth;
            throw $e;
        }
        --$this->depth;

        return $res;
    }
}

final class HookedRange
{
    public int $offset = 42;
    public int $computed {
        get => $this->offset + 1;
    }
}

$cFinally = new CounterWithFinally();
$cCatch   = new CounterWithCatch();
$range    = new HookedRange();
$n        = 2000;

foreach ([$cFinally, $cCatch] as $counter) {
    checkEqual($counter->step(41), 42, 'normal result');
    checkEqual($counter->depth, 0, 'normal cleanup');
    try {
        $counter->step(-1);
        throw new LogicException('expected exception');
    } catch (RuntimeException $e) {
        checkEqual($e->getMessage(), 'negative', 'exception propagation');
    }
    checkEqual($counter->depth, 0, 'exception cleanup');
}
checkEqual($range->computed * $n, array_sum(array_fill(0, $n, $range->computed)), 'invariant hook result');
environment();
compare([
    'try / finally (ZEND_FAST_CALL)' => static function () use ($cFinally, $n): void {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $acc += $cFinally->step($i);
        }
    },
    'try / catch + normal path restore' => static function () use ($cCatch, $n): void {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $acc += $cCatch->step($i);
        }
    },
    'property hook read inside loop' => static function () use ($range, $n): void {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $acc += $range->computed;
        }
    },
    'property hook hoisted before loop' => static function () use ($range, $n): void {
        $acc = 0;
        $val = $range->computed;
        for ($i = 0; $i < $n; ++$i) {
            $acc += $val;
        }
    },
], operationsPerCall: $n);
