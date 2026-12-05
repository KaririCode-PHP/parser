<?php

declare(strict_types=1);

// Steady-state cost of a parse: one warm-up pass, then N passes over every
// STEP-th corpus file. Run it twice under Cachegrind, with N = 0 and N = 2:
// (Ir(2) - Ir(0)) / 2 is the instruction count of one pass, without start-up,
// autoloading or the warm-up. 08-steady-state-instructions.sh does both runs.
// Usage: php 08-steady-state-instructions.php <parser dir> <passes> <step> <corpus dir>...
$root = $argv[1] ?? exit("usage: php 08-steady-state-instructions.php <parser dir> <passes> <step> <corpus dir>...\n");
require $root . '/vendor/autoload.php';

use KaririCode\Parser\Parser\PhpParser;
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
        $inputs[] = file_get_contents($path);
    }
}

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
