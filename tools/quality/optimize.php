<?php

declare(strict_types=1);

// ADR-009: cost of a full parse vs an Optimize-pass cache hit, on the
// largest corpus file. Median of 15 runs each.
// Usage: php tools/quality/optimize.php [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$files = corpus($argv[1] ?? null);
usort($files, static fn(string $a, string $b): int => filesize($b) <=> filesize($a));
$source = (string) file_get_contents($files[0]);
$median = static function (callable $run): float {
    $samples = [];
    for ($i = 0; $i < 15; ++$i) {
        $t0 = hrtime(true);
        $run();
        $samples[] = (hrtime(true) - $t0) / 1e6;
    }
    sort($samples);

    return $samples[7];
};

$cold   = $median(static fn() => (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false)));
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false, optimize: true);
$parser->parse($source, $config); // warm the cache
$hit    = $median(static fn() => $parser->parse($source, $config));

printf("optimize: %s (%.1f KB) | full parse %.2f ms | cache hit %.3f ms\n", basename($files[0]), strlen($source) / 1024, $cold, $hit);
