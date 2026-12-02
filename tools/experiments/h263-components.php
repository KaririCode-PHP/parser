<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/h21-bounded-bridge.php';
require __DIR__ . '/h26-reference-bridge.php';
require __DIR__ . '/h21-previous-batch.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\BoundedLspBridge;
use KaririCode\Parser\Integration\ReferenceLspBridge;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;

function lspDenseFixture(int $count, bool $multiline): array
{
    $unit = str_repeat("é😀abc", 256);
    $source = $multiline ? str_repeat($unit . "\r\n", 64) : str_repeat($unit, 64);
    $bag = new DiagnosticBag(max: 1024);
    for ($i = 0; $i < $count; ++$i) {
        $line = $multiline ? 1 + $i % 64 : 1;
        $start = $multiline ? ($line - 1) * (strlen($unit) + 2) : 0;
        $length = $multiline ? strlen($unit) : strlen($source);
        $a = $start + (($i * 7919) % ($length - 8));
        $b = $a + 7;
        $span = new Span(new Position($line, $a - $start, $a), new Position($line, $b - $start, $b));
        $bag->error(9501, PassKind::Parse, 'dense-' . $i, $span);
    }

    return [$source, $bag];
}

function convertH21(DiagnosticBag $bag, string $source, string $mode, string $encoding): array
{
    if ($mode === 'previous') {
        if ($encoding !== 'all') {
            throw new InvalidArgumentException('Previous comparator is multi-encoding only');
        }

        return batchLsp($bag, $source, 'php');
    }
    $bridge = match ($mode) {
        'direct' => new LspDiagnosticBridge(),
        'bounded' => new BoundedLspBridge(),
        default => new ReferenceLspBridge(),
    };
    if ($encoding !== 'all') {
        return $bridge->toLsp($bag, $source, PositionEncoding::from($encoding));
    }
    $out = [];
    foreach (PositionEncoding::cases() as $kind) {
        $out[$kind->name] = $bridge->toLsp($bag, $source, $kind);
    }

    return $out;
}

$mode = $argv[1] ?? 'reference';
$encoding = $argv[2] ?? 'all';
if (!in_array($mode, ['reference', 'direct', 'bounded'], true) || !in_array($encoding, ['utf-8', 'utf-16', 'utf-32', 'all'], true)) {
    throw new InvalidArgumentException('Unknown mode or encoding');
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(targetVersion: PhpVersion::Php86);
$inputs = [];
$manifest = hash_init('sha256');
foreach (['own' => dirname(__DIR__, 2) . '/build/h26-corpus/src', 'nikic' => dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib'] as $cohort => $root) {
    foreach (corpus($root) as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new RuntimeException('Unreadable corpus');
        }
        $inputs[] = $source;
        hash_update($manifest, $cohort . '/' . substr($file, strlen($root) + 1) . ':' . hash('sha256', $source) . "\n");
    }
}
$manifestDigest = hash_final($manifest);
if (count($inputs) !== 544) {
    throw new RuntimeException('Unexpected frozen corpus size');
}
function bucketFor(int $count): string
{
    return match (true) {
        $count === 0 => 'empty',
        $count < 16 => 'sparse',
        $count <= 1024 => 'bounded',
        default => 'over-cap',
    };
}

function gcDelta(array $before, array $after): array
{
    return ['runs' => $after['runs'] - $before['runs'], 'collected' => $after['collected'] - $before['collected'], 'roots_end' => $after['roots']];
}

function summarize(array $observations): array
{
    $sorted = $observations;
    sort($sorted, SORT_NUMERIC);
    $n = count($sorted);

    return ['p50_ms' => $sorted[(int) ceil(.5 * $n) - 1], 'p95_ms' => $sorted[(int) ceil(.95 * $n) - 1], 'observations_ms' => $observations];
}

// Instrumented end-to-end: measure phases in original order, without changing
// parser lifetime or excluding any source. Timers add overhead, so this is
// attribution evidence only, not a replacement for uninstrumented A/B.
$phaseSamples = [];
$digests = [];
$gcSamples = [];
for ($sample = -2; $sample < 20; ++$sample) {
    $times = ['parse' => 0, 'convert' => 0, 'serialize' => 0, 'hash' => 0, 'total' => 0];
    $gcBefore = gc_status();
    $outer = hrtime(true);
    $hash = hash_init('sha256');
    foreach ($inputs as $source) {
        $a = hrtime(true);
        $result = $parser->parse($source, $config);
        $b = hrtime(true);
        $output = convertH21($result->diagnostics, $source, $mode, $encoding);
        $c = hrtime(true);
        $payload = serialize([$result->ast, $output, $result->diagnostics->isTruncated()]);
        $d = hrtime(true);
        hash_update($hash, $payload);
        $e = hrtime(true);
        $times['parse'] += $b - $a;
        $times['convert'] += $c - $b;
        $times['serialize'] += $d - $c;
        $times['hash'] += $e - $d;
        unset($output, $payload);
    }
    $times['total'] = hrtime(true) - $outer;
    $digest = hash_final($hash);
    if ($sample >= 0) {
        foreach ($times as $key => $ns) {
            $phaseSamples[$key][] = $ns / 1e6;
        }
        $digests[] = $digest;
        $gcSamples[] = gcDelta($gcBefore, gc_status());
    }
}
if (count(array_unique($digests)) !== 1) {
    throw new RuntimeException('Unstable phase output');
}
unset($result, $parser);
$phaseRss = getrusage()['ru_maxrss'] * 1024;

// Independent conversion-only measurement with prebuilt diagnostic bags.
// Do not retain ASTs. Verify exact output for all variants before timing.
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$bags = ['empty' => [], 'sparse' => [], 'bounded' => [], 'over-cap' => []];
$inventory = [];
$histogram = [];
$admission = ['eligible' => 0, 'resolved' => 0, 'refused' => 0];
$convertHash = hash_init('sha256');
foreach ($inputs as $index => $source) {
    $bag = $parser->parse($source, $config)->diagnostics;
    $count = $bag->count();
    $bucket = bucketFor($count);
    $bags[$bucket][] = [$source, $bag];
    $histogram[$count] = ($histogram[$count] ?? 0) + 1;
    $eligible = $count >= 16 && $count <= 1024 && strlen($source) <= 1048576 && $encoding !== 'utf-8';
    $resolved = null;
    $admissionMs = null;
    if ($eligible) {
        ++$admission['eligible'];
        $kind = $encoding === 'all' ? PositionEncoding::Utf16 : PositionEncoding::from($encoding);
        $start = hrtime(true);
        $resolved = (new \KaririCode\Parser\Integration\BoundedLspCharacters($source, $kind))->resolve($bag) !== null;
        $admissionMs = (hrtime(true) - $start) / 1e6;
        ++$admission[$resolved ? 'resolved' : 'refused'];
    }
    $reference = convertH21($bag, $source, 'reference', $encoding);
    $direct = convertH21($bag, $source, 'direct', $encoding);
    $bounded = convertH21($bag, $source, 'bounded', $encoding);
    if ($reference !== $direct || $reference !== $bounded) {
        throw new RuntimeException('Isolated conversion identity failed at input ' . $index);
    }
    hash_update($convertHash, serialize($reference));
    $inventory[] = ['index' => $index, 'sha256' => hash('sha256', $source), 'bytes' => strlen($source), 'lines' => 1 + substr_count($source, "\n"), 'diagnostics' => $count, 'bucket' => $bucket, 'eligible' => $eligible, 'resolved' => $resolved, 'admission_ms' => $admissionMs];
}
unset($parser, $bag, $reference, $direct, $bounded);
ksort($histogram, SORT_NUMERIC);
$isolated = [];
$all = array_merge(...array_values($bags));
foreach (['all' => $all, ...$bags] as $bucket => $cases) {
    if ($cases === []) {
        continue;
    }
    // Fixed batches, no timed serialization/hash. Count the materialized
    // output and verify it separately against the untimed reference.
    $repeats = 16;
    $expectedCount = 0;
    foreach ($cases as [$source, $bag]) {
        $expectedCount += count(convertH21($bag, $source, 'reference', $encoding));
    }
    $observations = [];
    $gc = [];
    for ($sample = -2; $sample < 20; ++$sample) {
        $before = gc_status();
        $n = 0;
        $start = hrtime(true);
        for ($repeat = 0; $repeat < $repeats; ++$repeat) {
            foreach ($cases as [$source, $bag]) {
                $output = convertH21($bag, $source, $mode, $encoding);
                $n += count($output);
                unset($output);
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e6;
        if ($n !== $expectedCount * $repeats) {
            throw new RuntimeException('Output count mismatch');
        }
        if ($sample >= 0) {
            $observations[] = $elapsed;
            $gc[] = gcDelta($before, gc_status());
        }
    }
    $isolated[$bucket] = ['files' => count($cases), 'repeats' => $repeats, 'calls_per_sample' => count($cases) * $repeats, ...summarize($observations), 'gc' => $gc];
}
echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'encoding' => $encoding, 'files' => count($inputs), 'manifest' => $manifestDigest, 'digest' => $digests[0], 'convert_digest' => hash_final($convertHash), 'histogram' => $histogram, 'inventory' => $inventory, 'admission' => $admission, 'phases' => array_map(summarize(...), $phaseSamples), 'isolated' => $isolated, 'phase_gc' => $gcSamples, 'phase_rss_bytes' => $phaseRss, 'peak_rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
