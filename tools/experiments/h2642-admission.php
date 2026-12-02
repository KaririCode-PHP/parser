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
if (!in_array($mode, ['reference', 'direct', 'prefix256', 'prefix1024'], true) || !in_array($encoding, ['utf-8', 'utf-16', 'utf-32', 'all'], true)) {
    throw new InvalidArgumentException('Invalid experiment mode');
}
require __DIR__ . '/h2642-prefix-cache.php';

// Derive each public bridge from the exact integration candidate. Replace
// only the bounded Unicode resolver; admission and output renderer are intact.
$sourceCode = file_get_contents(dirname(__DIR__, 2) . '/src/Integration/LspDiagnosticBridge.php');
$needle = '(new BoundedLspCharacters($source, $encoding))->resolve($bag)';
if ($sourceCode === false || substr_count($sourceCode, $needle) !== 1 || substr_count($sourceCode, 'final class LspDiagnosticBridge') !== 1) {
    throw new RuntimeException('Unexpected bridge source');
}
foreach ([256, 1024] as $block) {
    $class = 'PrefixCache' . $block;
    $generated = str_replace(
        ['final class LspDiagnosticBridge', $needle],
        ['final class ' . $class, '(new ExperimentalPrefixCache($source, $encoding, ' . $block . '))->resolve($bag)'],
        $sourceCode,
    );
    $path = dirname(__DIR__, 2) . '/build/h2642/' . $class . '.php';
    file_put_contents($path, $generated);
    require $path;
}
$bridges = [
    'reference' => new ReferenceLspBridge(),
    'direct' => new LspDiagnosticBridge(),
    'prefix256' => new \KaririCode\Parser\Integration\PrefixCache256(),
    'prefix1024' => new \KaririCode\Parser\Integration\PrefixCache1024(),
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
// Holdout geometries: cyclic and clustered lines, with varied prefix
// lengths and input ordering; thresholds are fixed before observing these.
foreach ([16, 64, 256] as $count) {
    foreach ([4, 32] as $lineCount) {
        foreach ([16, 256] as $width) {
            $unit = str_repeat("é😀a", $width);
            $source = str_repeat($unit . "\n", $lineCount);
            foreach (['cyclic', 'clustered'] as $order) {
                $bag = new DiagnosticBag(max: 1024);
                for ($i = 0; $i < $count; ++$i) {
                    $line = $order === 'cyclic' ? $i % $lineCount : intdiv($i * $lineCount, $count);
                    $start = $line * (strlen($unit) + 1);
                    $column = ($i * 7919 + 13) % (strlen($unit) - 8);
                    $p = new Position($line + 1, $column, $start + $column);
                    $q = new Position($line + 1, $column + 7, $start + $column + 7);
                    $bag->error(9501, PassKind::Parse, 'holdout-' . $i, new Span($p, $q));
                }
                $lanes["holdout-$count-$lineCount-$width-$order"][] = [$source, $bag];
            }
        }
    }
}
// Preserve the historically important dense workload, including cyclic
// distribution across 64 lines. Same fixture geometry as H.2.6.
foreach ([16, 200, 1000] as $count) {
    foreach ([false, true] as $multiline) {
        $unit = str_repeat("é😀abc", 256);
        $source = $multiline ? str_repeat($unit . "\r\n", 64) : str_repeat($unit, 64);
        $bag = new DiagnosticBag(max: 1024);
        for ($i = 0; $i < $count; ++$i) {
            $line = $multiline ? 1 + $i % 64 : 1;
            $start = $multiline ? ($line - 1) * (strlen($unit) + 2) : 0;
            $length = $multiline ? strlen($unit) : strlen($source);
            $a = $start + (($i * 7919) % ($length - 8));
            $bag->error(9501, PassKind::Parse, 'dense-' . $i, new Span(new Position($line, $a - $start, $a), new Position($line, $a - $start + 7, $a + 7)));
        }
        $lanes['dense-' . $count . ($multiline ? '-multi' : '-single')][] = [$source, $bag];
    }
}
// Deliberately inconsistent column hints must not change output identity.
$source = "abc\né😀\n";
$bag = new DiagnosticBag(max: 1024);
for ($i = 0; $i < 32; ++$i) {
    $p = new Position(1, 99999, $i % 4);
    $bag->error(9501, PassKind::Parse, 'misleading-column', new Span($p, $p));
}
$lanes['misleading-column'][] = [$source, $bag];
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

// Untimed boundary contract tests: compare even invalid coordinate and
// truncated bag behavior. Each test is independent of measured cases.
$edgeCases = [];
foreach ([0, 1, 15, 16, 17, 1024, 1025] as $count) {
    $source = str_repeat("aé😀", 300) . "\r\n" . str_repeat("\x80\xffx", 400) . "\n";
    $bag = new DiagnosticBag(max: 2048);
    for ($i = 0; $i < $count; ++$i) {
        $offset = ($i * 7919) % 2100;
        $p = new Position(1, $offset, $offset);
        $bag->error(9501, PassKind::Parse, 'boundary-' . $i, new Span($p, $p));
    }
    $edgeCases[] = [$source, $bag];
}
foreach (["\n" . str_repeat("\n", 8191) . 'x', str_repeat("a", 1048577), "abc\né😀\n"] as $source) {
    $bag = new DiagnosticBag(max: 64);
    for ($i = 0; $i < 32; ++$i) {
        $p = new Position(1, $i, $i % 2 === 0 ? 0 : strlen($source));
        $bag->error(9501, PassKind::Parse, 'edge-' . $i, new Span($p, $p));
    }
    $edgeCases[] = [$source, $bag];
}
foreach ([[0, 0], [1, -1], [1, PHP_INT_MAX], [2, PHP_INT_MIN], [99, 5]] as [$line, $offset]) {
    $bag = new DiagnosticBag(max: 64);
    for ($i = 0; $i < 32; ++$i) {
        $p = new Position($line, 0, $offset);
        $bag->error(9501, PassKind::Parse, 'invalid-' . $i, new Span($p, $p));
    }
    $edgeCases[] = ["abc\né😀\n", $bag];
}
$edgeHash = hash_init('sha256');
foreach ($edgeCases as [$source, $bag]) {
    $outputs = [];
    foreach ($bridges as $name => $bridge) {
        try {
            $outputs[$name] = ['value', $convert($bridge, $source, $bag)];
        } catch (TypeError $error) {
            $outputs[$name] = ['type-error', $error::class];
        }
    }
    foreach ($outputs as $name => $value) {
        if ($value !== $outputs['reference']) {
            throw new RuntimeException('Boundary identity mismatch: ' . $name);
        }
    }
    hash_update($edgeHash, serialize($outputs['reference']));
}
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
    $repeats = str_starts_with($lane, 'dense-') ? 1 : max(1, (int) ceil(128 / count($cases)));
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
echo json_encode(['php' => PHP_VERSION, 'encoding' => $encoding, 'mode' => $mode, 'manifest' => hash_final($manifest), 'digest' => hash_final($identity), 'edge_digest' => hash_final($edgeHash), 'edge_cases' => count($edgeCases), 'lanes' => $report, 'peak_rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
