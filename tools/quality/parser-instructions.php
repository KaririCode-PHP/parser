<?php

declare(strict_types=1);

// Parse-only workload for Valgrind: one warm-up pass over the corpus, then
// <passes> timed-free passes, one engine per process. performance-gate.py
// runs it with 1 and 2 passes and takes the difference: one steady pass,
// without startup, file loading, autoloading or the first pass's compiles.
// Prints the corpus identity on stdout; Valgrind reports on stderr.
require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$engine = $argv[1] ?? '';
$root = $argv[2] ?? '';
$passes = filter_var($argv[3] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5]]);
if (!in_array($engine, ['kariricode', 'nikic'], true) || $root === '' || $passes === false) {
    throw new InvalidArgumentException('Usage: parser-instructions.php kariricode|nikic <corpus> <0..5 passes>');
}
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus file');
    }
    $inputs[] = $source;
    $manifest[] = [substr($file, strlen(rtrim($root, '/')) + 1), hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
if ($engine === 'kariricode') {
    $parser = new PhpParser();
    $config = new ParseConfig(bind: false, typeCheck: false);
    $pass = static function () use ($parser, $config, $inputs): void {
        foreach ($inputs as $source) {
            $result = $parser->parse($source, $config);
            unset($result);
        }
    };
} else {
    $parser = nikic();
    $pass = static function () use ($parser, $inputs): void {
        foreach ($inputs as $source) {
            try {
                $result = $parser->parse($source);
            } catch (PhpParser\Error) {
                $result = null;
            }
            unset($result);
        }
    };
}
for ($i = -1; $i < $passes; ++$i) {
    $pass();
}
echo json_encode([
    'engine' => $engine,
    'php' => PHP_VERSION,
    'files' => count($inputs),
    'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'nikic' => Composer\InstalledVersions::getReference('nikic/php-parser'),
    'passes' => $passes,
], JSON_THROW_ON_ERROR), PHP_EOL;
