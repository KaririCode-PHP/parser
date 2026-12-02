<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/h2/lsp-batch.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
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

$mode = $argv[1] ?? 'verify';
$lane = $argv[2] ?? 'ordinary';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(targetVersion: PhpVersion::Php86);
$inputs = [];
foreach ([dirname(__DIR__, 2) . '/src', dirname(__DIR__, 2) . '/vendor/nikic/php-parser/lib'] as $root) {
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
if ($mode === 'verify' || $mode === 'fallback') {
    $cases = $nativeChecks = 0;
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
            $prefix = substr($source, 0, $a);
            $line = 1 + substr_count($prefix, "\n");
            $p = new Position($line, 0, $a);
            $bag->warning(9501, PassKind::Parse, 'bytes', new Span($p, $p));
        }
        $dense[] = [$source, $bag];
    }
    $bad = new DiagnosticBag();
    $p = new Position(99, 0, 999);
    $bad->error(9501, PassKind::Parse, 'out-of-range', new Span($p, $p));
    $dense[] = ['abc', $bad];
    $dense[] = [str_repeat('x', 1048577), $bad];
    foreach ($dense as [$source, $bag]) {
        $expected = referenceLsp($bag, $source);
        foreach (['php', 'native'] as $variant) {
            if (batchLsp($bag, $source, $variant, true) !== $expected) {
                throw new RuntimeException('Multi-encoding mismatch');
            }
        }
        $queries = lspQueries($bag, $source);
        if ($queries !== null && $queries !== []) {
            $native = nativeLspCounts($source, $queries);
            if ($mode === 'verify') {
                if ($native !== phpLspCounts($source, $queries)) {
                    throw new RuntimeException('Native ABI unavailable or incorrect');
                }
                $nativeChecks += count($queries);
            } elseif ($native !== null) {
                throw new RuntimeException('Fallback probe unexpectedly used native');
            }
        }
        ++$cases;
    }
    echo json_encode(['cases' => $cases, 'native_endpoints' => $nativeChecks, 'mode' => $mode], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
if (!in_array($mode, ['reference', 'php', 'native'], true) || !in_array($lane, ['ordinary', 'dense', 'malformed'], true)) {
    throw new InvalidArgumentException('Invalid benchmark mode');
}
$times = [];
$hashes = [];
for ($sample = -1; $sample < 6; ++$sample) {
    $start = hrtime(true);
    $hash = hash_init('sha256');
    if ($lane === 'dense') {
        for ($repeat = 0; $repeat < 8; ++$repeat) {
            foreach ($dense as [$source, $bag]) {
                hash_update($hash, serialize(batchLsp($bag, $source, $mode)));
            }
        }
    } else {
        foreach ($lane === 'ordinary' ? $inputs : $fixtures as $source) {
            $result = $parser->parse($source, $config);
            hash_update($hash, serialize([$result->ast, batchLsp($result->diagnostics, $source, $mode), $result->diagnostics->isTruncated()]));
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
echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'lane' => $lane, 'files' => count($inputs), 'digest' => $hashes[0], 'p50_ms' => $times[2], 'p95_ms' => $times[5], 'rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
