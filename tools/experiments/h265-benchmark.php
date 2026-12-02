<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/h265-reference-bridge.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;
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
    $bridge = $mode === 'direct' ? new LspDiagnosticBridge() : new ReferenceLspBridge();
    if ($encoding !== 'all') {
        return $bridge->toLsp($bag, $source, PositionEncoding::from($encoding));
    }
    $out = [];
    foreach (PositionEncoding::cases() as $kind) {
        $out[$kind->name] = $bridge->toLsp($bag, $source, $kind);
    }

    return $out;
}

$mode = $argv[1] ?? 'verify';
$lane = $argv[2] ?? 'ordinary';
$encoding = $argv[3] ?? 'all';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(targetVersion: PhpVersion::Php86);
$inputs = [];
foreach ([dirname(__DIR__, 2) . '/build/h26-corpus/src', dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib'] as $root) {
    foreach (corpus($root) as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new RuntimeException('Unreadable input');
        }
        $inputs[] = $source;
    }
}
$fixtures = [
    "<?php \x01\x80\xbf\xf0\xf4\xff ;",
    "<?php\n\$a = 'é😀';\r\nfunction f( {",
    '<?php ' . str_repeat("\x01", 250),
    '<?php ' . str_repeat("é😀 \x01 ", 200),
    '<?php ' . str_repeat("function f( { \n", 80),
    '',
];
$dense = [lspDenseFixture(16, false), lspDenseFixture(200, false), lspDenseFixture(1000, false), lspDenseFixture(1000, true)];
if ($mode === 'verify') {
    $cases = $comparisons = 0;
    foreach ([...$inputs, ...$fixtures] as $source) {
        $dense[] = [$source, $parser->parse($source, $config)->diagnostics];
    }
    mt_srand(87422);
    for ($i = 0; $i < 128; ++$i) {
        $source = '';
        for ($j = 0; $j < 256; ++$j) {
            $source .= chr(mt_rand(0, 255));
        }
        $bag = new DiagnosticBag();
        for ($j = 0; $j < 24; ++$j) {
            $a = mt_rand(0, strlen($source));
            $line = 1 + substr_count(substr($source, 0, $a), "\n");
            $p = new Position($line, 0, $a);
            $bag->warning(9501, PassKind::Parse, 'bytes', new Span($p, $p));
        }
        $dense[] = [$source, $bag];
    }
    foreach ([0, 1, 15, 16, 17, 1024, 1025] as $count) {
        $source = "é😀\r\n" . str_repeat("\n", 4096) . 'tail';
        $bag = new DiagnosticBag(max: 2048);
        for ($j = 0; $j < $count; ++$j) {
            $p = new Position(1, 0, $j % 8);
            $bag->error(9501, PassKind::Parse, 'duplicate', new Span($p, $p));
        }
        $dense[] = [$source, $bag];
    }
    foreach ([[99, 999], [0, 0], [1, -1], [1, 999], [2, 0], [1, 7]] as [$line, $offset]) {
        $bag = new DiagnosticBag();
        $p = new Position($line, 0, $offset);
        for ($j = 0; $j < 20; ++$j) {
            $bag->error(9501, PassKind::Parse, 'inconsistent', new Span($p, $p));
        }
        $dense[] = ["abc\nxyz\n", $bag];
    }
    $dense[] = [str_repeat('x', 1048577), $dense[0][1]];
    $bag = new DiagnosticBag(max: 20, maxNonErrors: 20);
    $p = new Position(1, 0, 3);
    foreach (['error', 'warning', 'info', 'hint'] as $severity) {
        for ($j = 0; $j < 25; ++$j) {
            $bag->$severity(9501, PassKind::Parse, $severity, new Span($p, $p));
        }
    }
    $dense[] = ['abc', $bag];
    foreach ([[PHP_INT_MIN, PHP_INT_MIN], [PHP_INT_MAX, PHP_INT_MAX], [2, PHP_INT_MIN], [1, PHP_INT_MAX], [2, 5]] as [$line, $offset]) {
        $bag = new DiagnosticBag();
        $p = new Position($line, 0, $offset);
        $bag->warning(9501, PassKind::Parse, 'extreme', new Span($p, $p));
        $dense[] = ["é\nabc\n", $bag];
    }
    $bag = new DiagnosticBag();
    $p = new Position(100001, 0, 100000);
    $bag->warning(9501, PassKind::Parse, 'many-lines', new Span($p, $p));
    $dense[] = [str_repeat("\n", 100000), $bag];
    $emptyTruncated = new DiagnosticBag(max: 0, maxNonErrors: 0);
    $emptyTruncated->error(9501, PassKind::Parse, 'discarded', new Span(new Position(1, 0, 0), new Position(1, 0, 0)));
    $dense[] = [str_repeat("\n", 100000), $emptyTruncated];
    foreach ($dense as [$source, $bag]) {
        foreach (['utf-8', 'utf-16', 'utf-32', 'all'] as $encoding) {
            $outputs = [];
            foreach (['reference', 'direct'] as $variant) {
                try {
                    $outputs[] = convertH21($bag, $source, $variant, $encoding);
                } catch (TypeError $e) {
                    $outputs[] = $e::class;
                }
            }
            if ($outputs[0] !== $outputs[1]) {
                throw new RuntimeException('Public encoding contract mismatch');
            }
            ++$comparisons;
        }
        ++$cases;
    }
    echo json_encode(['cases' => $cases, 'comparisons' => $comparisons], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (!in_array($mode, ['reference', 'direct'], true) || !in_array($lane, ['ordinary', 'dense', 'malformed', 'malformed-convert', 'empty-convert'], true)
    || !in_array($encoding, ['utf-8', 'utf-16', 'utf-32', 'all'], true)) {
    throw new InvalidArgumentException('Invalid benchmark mode');
}
$times = [];
$hashes = [];
$tail = str_starts_with($lane, 'malformed');
$samples = $lane === 'dense' ? 6 : 20;
$fixtureBags = [];
if ($lane === 'malformed-convert') {
    foreach ($fixtures as $source) {
        $fixtureBags[] = [$source, $parser->parse($source, $config)->diagnostics];
    }
}
if ($lane === 'empty-convert') {
    $empty = new DiagnosticBag();
    foreach ($inputs as $source) {
        if ($parser->parse($source, $config)->diagnostics->count() !== 0) {
            throw new RuntimeException('Frozen ordinary corpus is no longer empty');
        }
    }
    $fixtureBags = array_map(static fn(string $source): array => [$source, $empty], $inputs);
}
for ($sample = -2; $sample < $samples; ++$sample) {
    $start = hrtime(true);
    $hash = hash_init('sha256');
    if ($lane === 'empty-convert') {
        for ($repeat = 0; $repeat < 16; ++$repeat) {
            foreach ($fixtureBags as [$source, $bag]) {
                hash_update($hash, serialize(convertH21($bag, $source, $mode, $encoding)));
            }
        }
    } elseif ($lane === 'dense') {
        for ($repeat = 0; $repeat < 1; ++$repeat) {
            foreach ($dense as [$source, $bag]) {
                hash_update($hash, serialize(convertH21($bag, $source, $mode, $encoding)));
            }
        }
    } elseif ($lane === 'malformed-convert') {
        for ($repeat = 0; $repeat < 16; ++$repeat) {
            foreach ($fixtureBags as [$source, $bag]) {
                hash_update($hash, serialize(convertH21($bag, $source, $mode, $encoding)));
            }
        }
    } else {
        for ($repeat = 0; $repeat < ($tail ? 16 : 1); ++$repeat) {
            foreach ($lane === 'ordinary' ? $inputs : $fixtures as $source) {
                $result = $parser->parse($source, $config);
                hash_update($hash, serialize([$result->ast, convertH21($result->diagnostics, $source, $mode, $encoding), $result->diagnostics->isTruncated()]));
            }
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($sample >= 0) {
        $times[] = $elapsed;
        $hashes[] = hash_final($hash);
    }
}
if (count(array_unique($hashes)) !== 1) {
    throw new RuntimeException('Unstable output');
}
sort($times, SORT_NUMERIC);
echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'lane' => $lane, 'encoding' => $encoding, 'files' => count($inputs), 'digest' => $hashes[0], 'samples' => $samples, 'p50_ms' => $times[(int) ceil(.5 * $samples) - 1], 'p95_ms' => $times[(int) ceil(.95 * $samples) - 1], 'observations_ms' => $times, 'rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
