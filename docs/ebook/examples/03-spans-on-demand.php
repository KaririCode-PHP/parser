<?php

declare(strict_types=1);

// Strategy 2b: positions on demand, one per token index. AST nodes only
// reference the first and the last token of each construct; building
// positions for every token is work nobody reads.
require __DIR__ . '/bench.php';

final readonly class Position { public function __construct(public int $line, public int $column, public int $offset) {} }

$n       = 20000;
$offsets = range(0, $n * 4, 4);
$lines   = array_map(static fn (int $o): int => intdiv($o, 80) + 1, $offsets);
// About 35 % of the tokens bound some node, with repeats (nested nodes).
mt_srand(7);
$demanded = [];
for ($i = 0; $i < (int) ($n * 0.6); ++$i) {
    $demanded[] = mt_rand(0, $n - 1) & ~1;
}

environment();
compare([
    'eager: a Position for every token' => static function () use ($n, $offsets, $lines, $demanded): void {
        $starts = [];
        for ($i = 0; $i < $n; ++$i) {
            $starts[$i] = new Position($lines[$i], $offsets[$i] % 80, $offsets[$i]);
        }
        foreach ($demanded as $i) { $starts[$i]; }
    },
    'on demand, cached per index (??=)' => static function () use ($n, $offsets, $lines, $demanded): void {
        $starts = array_fill(0, $n, null);
        foreach ($demanded as $i) {
            $starts[$i] ??= new Position($lines[$i], $offsets[$i] % 80, $offsets[$i]);
        }
    },
], operationsPerCall: $n);
