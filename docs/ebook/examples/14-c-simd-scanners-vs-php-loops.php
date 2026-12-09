<?php

declare(strict_types=1);

// SPEC-004 §5.17 / KC-PERF-023, KC-PERF-024, KC-PERF-025:
// Compares PHP byte-by-byte scanning & `explode("\n", substr(...))` against
// native primitives (`strcspn`, `strpos`, `strspn`, `!str_contains()`).
require __DIR__ . '/bench.php';

$payload = str_repeat("    line of plain text without escapes or interpolation\n", 500);
$len     = strlen($payload);
$plain   = str_repeat("plain_identifier_chunk_", 400);

environment();
printf("Payload: %d bytes (%d lines)\n\n", $len, substr_count($payload, "\n"));
$variants = [
    'byte-by-byte PHP scan for \\n or $' => static function () use ($payload, $len): int {
        $hits = 0;
        for ($i = 0; $i < $len; ++$i) {
            $ch = $payload[$i];
            if ($ch === "\n" || $ch === '$') {
                ++$hits;
            }
        }
        return $hits;
    },
    'native strcspn() run loop' => static function () use ($payload, $len): int {
        $hits = 0;
        $i    = 0;
        while ($i < $len) {
            $i += strcspn($payload, "\n$", $i);
            if ($i < $len) {
                ++$hits;
                ++$i;
            }
        }
        return $hits;
    },
    'heredoc indent: explode("\n", substr)' => static function () use ($payload): int {
        $min = PHP_INT_MAX;
        foreach (explode("\n", $payload) as $line) {
            if ($line !== '') {
                $sp = strspn($line, ' ');
                if ($sp < $min) {
                    $min = $sp;
                }
            }
        }
        return $min;
    },
    'heredoc indent: offset-based strpos+strspn' => static function () use ($payload, $len): int {
        $min = PHP_INT_MAX;
        $pos = 0;
        while ($pos < $len) {
            $nl = strpos($payload, "\n", $pos);
            $end = $nl === false ? $len : $nl;
            if ($end > $pos) {
                $sp = strspn($payload, ' ', $pos, $end - $pos);
                if ($sp < $min) {
                    $min = $sp;
                }
            }
            $pos = $end + 1;
        }
        return $min;
    },
    'PCRE preg_replace without guard' => static function () use ($plain): string {
        return preg_replace('/\\\\([nrt\\\\$"])/', '$1', $plain);
    },
    '!str_contains() guard before PCRE' => static function () use ($plain): string {
        if (str_contains($plain, '\\')) {
            return preg_replace('/\\\\([nrt\\\\$"])/', '$1', $plain);
        }
        return $plain;
    },
];
$tests = array_values($variants);
foreach ([[0, 1], [2, 3], [4, 5]] as [$a, $b]) { checkEqual($tests[$a](), $tests[$b](), 'paired scan output'); }
compare($variants, operationsPerCall: 1);
