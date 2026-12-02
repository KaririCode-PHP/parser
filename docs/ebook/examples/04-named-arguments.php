<?php

declare(strict_types=1);

// The cost of a gate: named arguments on a hot constructor. For userland
// functions the name is resolved at run time (cached per call site) and the
// call then checks for missing arguments.
require __DIR__ . '/bench.php';

final readonly class Position { public function __construct(public int $line, public int $column, public int $offset) {} }

environment();
compare([
    'positional: new Position(1, 2, 3)' => static function (): void {
        for ($i = 0; $i < 1000; ++$i) { new Position($i, 2, 3); }
    },
    'named: new Position(line:, column:, offset:)' => static function (): void {
        for ($i = 0; $i < 1000; ++$i) { new Position(line: $i, column: 2, offset: 3); }
    },
], operationsPerCall: 1000);
