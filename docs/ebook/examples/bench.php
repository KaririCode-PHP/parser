<?php

declare(strict_types=1);

/**
 * Minimal harness for the examples: measures each variant in interleaved
 * rounds and reports the minimum and the median in nanoseconds per operation.
 *
 * Usage in the examples: compare(['name' => fn () => ...], operationsPerCall: N);
 * Pin the process to one core and disable OPcache to compare with the book:
 * taskset -c 1 php -d opcache.enable_cli=0 01-enum-dispatch.php
 */
function compare(array $variants, int $operationsPerCall = 1, int $rounds = 15, float $targetSeconds = 0.05): void
{
    // Warm-up and calibration: how many calls fit in about targetSeconds.
    $calls = [];
    foreach ($variants as $name => $fn) {
        $fn();
        $n     = 1;
        $start = hrtime(true);
        do {
            for ($i = 0; $i < $n; ++$i) {
                $fn();
            }
            $elapsed = (hrtime(true) - $start) / 1e9;
            $n *= 2;
        } while ($elapsed < $targetSeconds / 4);
        $calls[$name] = max(1, (int) ($n * $targetSeconds / max($elapsed, 1e-9) / 2));
    }

    $samples = array_fill_keys(array_keys($variants), []);
    $names   = array_keys($variants);
    for ($r = 0; $r < $rounds; ++$r) {
        // Rotating order: no variant always runs first or last.
        $order = array_merge(array_slice($names, $r % count($names)), array_slice($names, 0, $r % count($names)));
        foreach ($order as $name) {
            $fn    = $variants[$name];
            $n     = $calls[$name];
            $start = hrtime(true);
            for ($i = 0; $i < $n; ++$i) {
                $fn();
            }
            $samples[$name][] = (hrtime(true) - $start) / ($n * $operationsPerCall);
        }
    }

    $base = null;
    printf("%-40s %12s %12s %9s\n", 'variant', 'min ns/op', 'median', 'relative');
    foreach ($samples as $name => $values) {
        sort($values);
        $min    = $values[0];
        $median = $values[intdiv(count($values), 2)];
        $base ??= $min;
        printf("%-40s %12.2f %12.2f %8.2fx\n", $name, $min, $median, $min / $base);
    }
    echo "\n";
}

/** Measurement environment, for the book's tables. */
function environment(): void
{
    printf("PHP %s, opcache=%s, jit=%s\n\n", PHP_VERSION, ini_get('opcache.enable_cli') ? 'on' : 'off', function_exists('opcache_get_status') && (opcache_get_status()['jit']['enabled'] ?? false) ? 'on' : 'off');
}
