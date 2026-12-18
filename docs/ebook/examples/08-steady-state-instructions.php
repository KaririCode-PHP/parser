<?php

declare(strict_types=1);

// Steady-state cost of a parse: one warm-up pass, then N passes over every
// STEP-th corpus file. Compare adjacent differences Ir(1)-Ir(0) and
// Ir(2)-Ir(1); stability must be assessed, not assumed.
// Usage: php 08-steady-state-instructions.php <parser dir> <passes> <step> <corpus dir>...
if (count($argv) < 5) { throw new InvalidArgumentException('Expected root, passes, step, corpus'); }
require __DIR__ . '/bench.php';
ebookRequireMode();
$root = $argv[1];
require $root . '/vendor/autoload.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$passes = (int) ($argv[2] ?? 0);
$step   = max(1, (int) ($argv[3] ?? 4));
$files  = [];

foreach (array_slice($argv, 4) as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        // The book's corpora leave out files of 60 KB or more.
        if ($file->getExtension() === 'php' && $file->getSize() < 60_000) {
            $files[] = $file->getPathname();
        }
    }
}

sort($files);
$inputs = [];
foreach ($files as $i => $path) {
    if ($i % $step === 0) {
        $input = file_get_contents($path);
        if ($input === false) { throw new RuntimeException("Cannot read $path"); }
        $inputs[] = $input;
    }
}

if ($inputs === []) { throw new RuntimeException('Empty selected corpus'); }
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false);
$run    = static function () use ($parser, $config, $inputs): void {
    foreach ($inputs as $source) {
        $parser->parse($source, $config);
    }
};

$run();
for ($i = 0; $i < $passes; ++$i) {
    $run();
}
