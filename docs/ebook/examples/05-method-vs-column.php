<?php

declare(strict_types=1);

// Strategy 4 (updated for Edition 1.0 / ADR-022): read the column directly,
// with the method as the fallback. Compares:
//   1. Method call ($cursor->kind())
//   2. Column read via ?? (Edition 0.3 — emits ZEND_COALESCE, observed in the selected JIT profile)
//   3. Column read via isset() ? : (ADR-022 / PR #197 — observed inline in selected traces)
require __DIR__ . '/bench.php';

final class Cursor
{
    public int $position = 0;

    /** @param list<string>|null $kinds */
    public function __construct(public ?array $kinds) {}

    public function kind(): string
    {
        return $this->kinds === null ? 'Eof' : (isset($this->kinds[$this->position]) ? $this->kinds[$this->position] : 'Eof');
    }
}

$kinds  = array_fill(0, 1000, 'Variable');
$cursor = new Cursor($kinds);

// Validate ordinary, missing, null and streaming fallback reads outside timing.
foreach ([['Variable', null, 'Eof'], null] as $data) {
    $test = new Cursor($data);
    for ($test->position = 0; $test->position < 5; ++$test->position) {
        $p = $test->position;
        checkEqual($data[$p] ?? $test->kind(), $test->kind(), 'coalesce');
        checkEqual(isset($data[$p]) ? $data[$p] : $test->kind(), $test->kind(), 'isset');
    }
}
environment();
compare([
    'method: $cursor->kind()' => static function () use ($cursor): void {
        for ($cursor->position = 0; $cursor->position < 1000; ++$cursor->position) {
            $cursor->kind();
        }
    },
    'column (??): $kinds[$pos] ?? kind()' => static function () use ($cursor): void {
        $kinds = $cursor->kinds;
        for ($cursor->position = 0; $cursor->position < 1000; ++$cursor->position) {
            $kinds[$cursor->position] ?? $cursor->kind();
        }
    },
    'column (isset): isset($k[$p]) ? : kind()' => static function () use ($cursor): void {
        $kinds = $cursor->kinds;
        for ($cursor->position = 0; $cursor->position < 1000; ++$cursor->position) {
            isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->kind();
        }
    },
], operationsPerCall: 1000);
