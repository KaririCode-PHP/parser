<?php

declare(strict_types=1);

// Devkit counts all passes. The ADR-021 driver adds one warm-up itself.
$total = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 6]]);
if ($total === false) {
    throw new InvalidArgumentException('Expected 1 to 6 total passes');
}
$argv = [__FILE__, 'kariricode', dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib', (string) ($total - 1)];
require __DIR__ . '/parser-instructions.php';
