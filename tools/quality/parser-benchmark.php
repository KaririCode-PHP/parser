<?php

declare(strict_types=1);

// One engine per process, same sorted corpus; timing excludes file loading.
// Engines: this parser (parse only: bind and typeCheck off), nikic/php-parser
// from this package's vendor/, and tolerant-php-parser (Microsoft's or
// Phpactor's fork, which share the Microsoft\\PhpParser namespace) from an
// isolated install named by TOLERANT_AUTOLOAD. Acceptance is checked on the
// two warm-up samples only, so the timed samples run nothing but the parses.
require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use Composer\InstalledVersions;
use PhpParser\Error;

$engine = $argv[1] ?? '';
$root = $argv[2] ?? 'src';
$samples = filter_var($argv[3] ?? '20', FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 100]]);
if (!in_array($engine, ['kariricode', 'nikic', 'tolerant'], true) || $samples === false) {
    throw new InvalidArgumentException('Usage: [TOLERANT_AUTOLOAD=vendor/autoload.php] parser-benchmark.php kariricode|nikic|tolerant [corpus directory or PHP file] [5..100 samples]');
}
if ($engine === 'tolerant') {
    $autoload = getenv('TOLERANT_AUTOLOAD');
    if (!is_string($autoload) || !is_file($autoload)) {
        throw new InvalidArgumentException('TOLERANT_AUTOLOAD must name the autoload.php of an isolated tolerant-php-parser install');
    }
    require $autoload;
}
$inputs = [];
$manifest = [];
$bytes = 0;
$subset = getenv('COMPETITION_INDICES');
$indices = $subset === false ? null : array_flip(json_decode($subset, true, flags: JSON_THROW_ON_ERROR));
// A named file is an explicit workload, including sizes outside the corpus filter.
foreach (is_file($root) ? [$root] : corpus($root) as $index => $file) {
    if ($indices !== null && !isset($indices[$index])) {
        continue;
    }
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
if ($engine === 'kariricode') {
    benchmarkApi(PhpParser::class);
}
$parser = match ($engine) {
    'kariricode' => new PhpParser(),
    'nikic' => nikic(),
    'tolerant' => new Microsoft\PhpParser\Parser(),
};
$config = $engine === 'kariricode' ? new ParseConfig(bind: false, typeCheck: false) : null;
$times = [];
$acceptance = null;
for ($sample = -2; $sample < $samples; ++$sample) {
    $accepted = [];
    $start = hrtime(true);
    foreach ($inputs as $source) {
        if ($parser instanceof PhpParser) {
            $result = $parser->parse($source, $config);
            if ($sample < 0) {
                $accepted[] = !$result->hasErrors() && $result->ast !== null;
            }
        } elseif ($parser instanceof Microsoft\PhpParser\Parser) {
            $result = $parser->parseSourceFile($source);
            if ($sample < 0) {
                $accepted[] = Microsoft\PhpParser\DiagnosticsProvider::getDiagnostics($result) === [];
            }
        } else {
            try {
                $result = $parser->parse($source);
                $ok = $result !== null;
            } catch (Error) {
                $ok = false;
            }
            if ($sample < 0) {
                $accepted[] = $ok;
            }
        }
        unset($result);
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($sample < 0) {
        if ($acceptance !== null && $accepted !== $acceptance) {
            throw new RuntimeException('Unstable corpus acceptance');
        }
        $acceptance = $accepted;
    } else {
        $times[] = $elapsed;
    }
}
sort($times, SORT_NUMERIC);
$percentile = static fn(float $p): float => $times[(int) ceil($p * count($times)) - 1];
$usage = PHP_OS_FAMILY === 'Linux' ? getrusage() : false;
$opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode([
    'engine' => $engine, 'php' => PHP_VERSION,
    'nikic_version' => InstalledVersions::getPrettyVersion('nikic/php-parser'),
    'nikic_reference' => InstalledVersions::getReference('nikic/php-parser'),
    'tolerant' => $engine === 'tolerant' ? tolerant() : null,
    'opcache_cli' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'),
    'jit_active' => is_array($opcache) && ($opcache['jit']['on'] ?? false),
    'revision' => trim((string) shell_exec('git rev-parse HEAD')),
    'manifest' => $manifest, 'acceptance' => $acceptance,
    'opcache_active' => is_array($opcache) && ($opcache['opcache_enabled'] ?? false),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'acceptance_digest' => hash('sha256', json_encode($acceptance, JSON_THROW_ON_ERROR)),
    'accepted' => count(array_filter($acceptance)), 'files' => count($inputs), 'bytes' => $bytes,
    'samples_ms' => $times, 'p50_ms' => $percentile(0.5), 'p95_ms' => $percentile(0.95), 'p99_ms' => $percentile(0.99),
    'bytes_per_second_p50' => $bytes / ($percentile(0.5) / 1000),
    'peak_php_bytes' => memory_get_peak_usage(true),
    'peak_rss_bytes' => is_array($usage) && isset($usage['ru_maxrss']) ? $usage['ru_maxrss'] * 1024 : null,
    'diagnostic_only' => true,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;

/** @return array{package: string, version: ?string, reference: ?string} the tolerant-php-parser install this process loaded */
function tolerant(): array
{
    foreach (['phpactor/tolerant-php-parser', 'microsoft/tolerant-php-parser'] as $package) {
        if (InstalledVersions::isInstalled($package)) {
            return ['package' => $package, 'version' => InstalledVersions::getPrettyVersion($package), 'reference' => InstalledVersions::getReference($package)];
        }
    }

    throw new RuntimeException('No tolerant-php-parser install is loaded');
}
