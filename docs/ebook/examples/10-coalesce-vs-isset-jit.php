<?php

declare(strict_types=1);

// Isolate null-coalescing and min/max as separate factors. Integer fixtures only.
require __DIR__ . '/bench.php';
$vals = array_map(static fn(int $i): int => ($i * 37) % 1000, range(0, 1999));
$vals[12] = null;
unset($vals[31]);
$n = 2000;
$variants = [
    'coalesce + min/max' => static function () use ($vals, $n): int {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $a = $vals[$i] ?? 0;
            $b = $vals[$i + 1] ?? 0;
            $acc += 2 * min($a, $b) + max($a, $b);
        }
        return $acc;
    },
    'coalesce + ternary' => static function () use ($vals, $n): int {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $a = $vals[$i] ?? 0;
            $b = $vals[$i + 1] ?? 0;
            $acc += 2 * ($a <= $b ? $a : $b) + ($a >= $b ? $a : $b);
        }
        return $acc;
    },
    'isset + min/max' => static function () use ($vals, $n): int {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $a = isset($vals[$i]) ? $vals[$i] : 0;
            $b = isset($vals[$i + 1]) ? $vals[$i + 1] : 0;
            $acc += 2 * min($a, $b) + max($a, $b);
        }
        return $acc;
    },
    'isset + ternary' => static function () use ($vals, $n): int {
        $acc = 0;
        for ($i = 0; $i < $n; ++$i) {
            $a = isset($vals[$i]) ? $vals[$i] : 0;
            $b = isset($vals[$i + 1]) ? $vals[$i + 1] : 0;
            $acc += 2 * ($a <= $b ? $a : $b) + ($a >= $b ? $a : $b);
        }
        return $acc;
    },
];
$expected = reset($variants)();
foreach ($variants as $name => $fn) { checkEqual($fn(), $expected, $name); }
environment();
compare($variants, operationsPerCall: $n);
