<?php

declare(strict_types=1);

// One engine per process, same sorted corpus; timing excludes file loading.
require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use Composer\InstalledVersions;
use PhpParser\Error;

$engine = $argv[1] ?? '';
$root = $argv[2] ?? 'src';
$samples = filter_var($argv[3] ?? '20', FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 100]]);
if (!in_array($engine, ['kariricode', 'nikic'], true) || $samples === false) {
    throw new InvalidArgumentException('Usage: parser-benchmark.php kariricode|nikic [corpus] [5..100 samples]');
}
$inputs = [];
$manifest = [];
$bytes = 0;
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus file');
    }
    $inputs[] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
    $bytes += strlen($source);
}
if ($inputs === [] || $bytes === 0) {
    throw new RuntimeException('Empty corpus');
}
$parser = $engine === 'kariricode' ? new PhpParser() : nikic();
$config = $engine === 'kariricode' ? new ParseConfig(bind: false, typeCheck: false) : null;
$times = [];
$acceptance = null;
for ($sample = -2; $sample < $samples; ++$sample) {
    $accepted = [];
    $start = hrtime(true);
    foreach ($inputs as $source) {
        if ($parser instanceof PhpParser) {
            $result = $parser->parse($source, $config);
            $accepted[] = !$result->hasErrors() && $result->ast !== null;
        } else {
            try {
                $result = $parser->parse($source);
                $accepted[] = $result !== null;
            } catch (Error) {
                $accepted[] = false;
            }
        }
        unset($result);
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($acceptance !== null && $accepted !== $acceptance) {
        throw new RuntimeException('Unstable corpus acceptance');
    }
    $acceptance = $accepted;
    if ($sample >= 0) {
        $times[] = $elapsed;
    }
}
sort($times, SORT_NUMERIC);
$percentile = static fn(float $p): float => $times[(int) ceil($p * count($times)) - 1];
$usage = PHP_OS_FAMILY === 'Linux' ? getrusage() : false;
echo json_encode([
    'engine' => $engine, 'php' => PHP_VERSION,
    'nikic_version' => InstalledVersions::getPrettyVersion('nikic/php-parser'),
    'nikic_reference' => InstalledVersions::getReference('nikic/php-parser'),
    'opcache_cli' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'),
    'revision' => trim((string) shell_exec('git rev-parse HEAD')),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'acceptance_digest' => hash('sha256', json_encode($acceptance, JSON_THROW_ON_ERROR)),
    'accepted' => count(array_filter($acceptance)), 'files' => count($inputs), 'bytes' => $bytes,
    'samples_ms' => $times, 'p50_ms' => $percentile(0.5), 'p95_ms' => $percentile(0.95), 'p99_ms' => $percentile(0.99),
    'bytes_per_second_p50' => $bytes / ($percentile(0.5) / 1000),
    'peak_php_bytes' => memory_get_peak_usage(true),
    'peak_rss_bytes' => is_array($usage) && isset($usage['ru_maxrss']) ? $usage['ru_maxrss'] * 1024 : null,
    'diagnostic_only' => true,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
