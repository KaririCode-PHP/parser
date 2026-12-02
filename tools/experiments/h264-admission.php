<?php

declare(strict_types=1);
require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/h26-reference-bridge.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Integration\ReferenceLspBridge;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

$mode = $argv[1];
$encoding = $argv[2];
if (!in_array($mode, ['reference', 'direct', 'min32', 'min64'], true) || !in_array($encoding, ['utf-8', 'utf-16', 'utf-32', 'all'], true)) {
    throw new InvalidArgumentException('Invalid experiment mode');
}
// Generate disposable policy variants from the exact production adapter.
// Only the lower admission threshold changes. No source file is rewritten.
$sourceCode = file_get_contents(dirname(__DIR__, 2) . '/src/Integration/LspDiagnosticBridge.php');
if ($sourceCode === false || substr_count($sourceCode, '$count >= 16') !== 1 || substr_count($sourceCode, 'final class LspDiagnosticBridge') !== 1) {
    throw new RuntimeException('Unexpected bridge source');
}
foreach ([32, 64] as $min) {
    $class = 'AdmissionMin' . $min;
    $generated = str_replace(['final class LspDiagnosticBridge', '$count >= 16'], ['final class ' . $class, '$count >= ' . $min], $sourceCode);
    $path = dirname(__DIR__, 2) . '/build/h264/' . $class . '.php';
    file_put_contents($path, $generated);
    require $path;
}
$bridges = [
    'reference' => new ReferenceLspBridge(),
    'direct' => new LspDiagnosticBridge(),
    'min32' => new \KaririCode\Parser\Integration\AdmissionMin32(),
    'min64' => new \KaririCode\Parser\Integration\AdmissionMin64(),
];
$convert = static function (object $bridge, string $source, DiagnosticBag $bag) use ($encoding): array {
    if ($encoding !== 'all') {
        return $bridge->toLsp($bag, $source, PositionEncoding::from($encoding));
    }
    $out = [];
    foreach (PositionEncoding::cases() as $kind) {
        $out[$kind->name] = $bridge->toLsp($bag, $source, $kind);
    }
    return $out;
};
$lanes = [];
// Same diagnostic density, varied line geometry. The long-prefix case
// stresses repeated Unicode prefix scans; scattered short lines stress
// endpoint grouping overhead. All offsets are byte offsets.
foreach ([1, 8, 15, 16, 17, 32, 64, 128] as $count) {
    foreach (['short-shared', 'long-shared', 'scattered'] as $shape) {
        $unit = str_repeat("é😀abc", $shape === 'long-shared' ? 1024 : 8);
        $source = $shape === 'scattered' ? str_repeat($unit . "\n", 128) : $unit;
        $bag = new DiagnosticBag(max: 1024);
        for ($i = 0; $i < $count; ++$i) {
            $line = $shape === 'scattered' ? $i + 1 : 1;
            $start = ($line - 1) * (strlen($unit) + 1);
            $a = $start + (($i * 7919 + 13) % (strlen($unit) - 8));
            $p = new Position($line, $a - $start, $a);
            $q = new Position($line, $a - $start + 7, $a + 7);
            $bag->error(9501, PassKind::Parse, 'synthetic-' . $i, new Span($p, $q));
        }
        $lanes[$shape . '-' . $count][] = [$source, $bag];
    }
}
// Deterministically sampled real-derived documents, edited at the PHP
// opener. Actual diagnostic counts (not intended counts) drive inventory.
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(targetVersion: PhpVersion::Php86);
foreach ([dirname(__DIR__, 2) . '/build/h26-corpus/src', dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib'] as $root) {
    $eligible = [];
    foreach (corpus($root) as $file) {
        $source = file_get_contents($file);
        if ($source !== false && str_starts_with($source, '<?php') && strlen($source) < 32768) {
            $eligible[] = $source;
        }
    }
    if (count($eligible) < 12) {
        throw new RuntimeException('Insufficient real-derived corpus');
    }
    for ($i = 0; $i < 12; ++$i) {
        $original = $eligible[(int) floor($i * count($eligible) / 12)];
        foreach ([1, 8, 32] as $n) {
            $edited = substr_replace($original, ' ' . str_repeat("\x01 ", $n), 5, 0);
            $bag = $parser->parse($edited, $config)->diagnostics;
            $count = $bag->count();
            $bucket = $count === 0 ? 'empty' : ($count < 16 ? 'sparse' : 'bounded');
            $lanes['edited-' . $bucket][] = [$edited, $bag];
        }
        $edited = substr($original, 0, max(6, strlen($original) - 17));
        $bag = $parser->parse($edited, $config)->diagnostics;
        $count = $bag->count();
        $bucket = $count === 0 ? 'empty' : ($count < 16 ? 'sparse' : 'bounded');
        $lanes['edited-' . $bucket][] = [$edited, $bag];
    }
}
unset($parser);
ksort($lanes);
$report = [];
$identity = hash_init('sha256');
$manifest = hash_init('sha256');
foreach ($lanes as $lane => $cases) {
    $counts = [];
    $expected = 0;
    foreach ($cases as [$source, $bag]) {
        $counts[] = $bag->count();
        hash_update($manifest, serialize([$lane, hash('sha256', $source), $bag->all()]));
        $reference = $convert($bridges['reference'], $source, $bag);
        foreach ($bridges as $name => $bridge) {
            if ($convert($bridge, $source, $bag) !== $reference) {
                throw new RuntimeException('Output mismatch ' . $lane . ' ' . $name);
            }
        }
        hash_update($identity, serialize($reference));
        $expected += count($reference);
    }
    $repeats = max(1, (int) ceil(128 / count($cases)));
    // Retain raw samples; no hash or parsing inside the timed region.
    $times = [];
    for ($sample = -2; $sample < 10; ++$sample) {
        $n = 0;
        $start = hrtime(true);
        for ($repeat = 0; $repeat < $repeats; ++$repeat) {
            foreach ($cases as [$source, $bag]) {
                $output = $convert($bridges[$mode], $source, $bag);
                $n += count($output);
                unset($output);
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e6;
        if ($n !== $expected * $repeats) {
            throw new RuntimeException('Output count mismatch');
        }
        if ($sample >= 0) {
            $times[] = $elapsed;
        }
    }
    $sorted = $times;
    sort($sorted, SORT_NUMERIC);
    $report[$lane] = ['cases' => count($cases), 'diagnostics' => $counts, 'repeats' => $repeats, 'p50_ms' => $sorted[4], 'p95_ms' => $sorted[9], 'observations_ms' => $times];
}
echo json_encode(['php' => PHP_VERSION, 'encoding' => $encoding, 'mode' => $mode, 'manifest' => hash_final($manifest), 'digest' => hash_final($identity), 'lanes' => $report, 'peak_rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
