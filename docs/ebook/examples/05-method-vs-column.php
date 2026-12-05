<?php

declare(strict_types=1);

// Strategy 4: read the column directly, with the method as the fallback. In
// columnar mode the read makes no call; when streaming, ?? falls back to the
// method, so the sequence of reads (and of budget checkpoints) is unchanged.
require __DIR__ . '/bench.php';

final class Cursor
{
    public int $position = 0;

    /** @param list<string>|null $kinds */
    public function __construct(public ?array $kinds) {}

    public function kind(): string
    {
        return $this->kinds === null ? 'Eof' : $this->kinds[$this->position] ?? 'Eof';
    }
}

$kinds  = array_fill(0, 1000, 'Variable');
$cursor = new Cursor($kinds);

environment();
compare([
    'method: $cursor->kind()' => static function () use ($cursor): void {
        for ($cursor->position = 0; $cursor->position < 1000; ++$cursor->position) { $cursor->kind(); }
    },
    'column: $cursor->kinds[$pos] ?? kind()' => static function () use ($cursor): void {
        for ($cursor->position = 0; $cursor->position < 1000; ++$cursor->position) { $cursor->kinds[$cursor->position] ?? $cursor->kind(); }
    },
], operationsPerCall: 1000);
