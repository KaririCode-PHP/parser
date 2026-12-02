<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/j43-structural-index.php';
require __DIR__ . '/j433-adaptive.php';

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$mode = $argv[1] ?? '';
$requests = (int) ($argv[2] ?? 1);
$manifest = $argv[3] ?? '';
$batchSize = (int) ($argv[4] ?? 4);
if (!in_array($mode, ['verify', 'reference', 'array', 'fused', 'adaptive'], true) || !in_array($requests, [1, 8, 16], true)) {
    throw new InvalidArgumentException('Invalid arguments');
}
$inputs = [];
foreach (json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) as $entry) {
    $source = file_get_contents($entry['path']);
    if ($source === false || hash('sha256', $source) !== $entry['sha256']) {
        throw new RuntimeException('Manifest mismatch');
    }
    $inputs[$entry['id']] = $source;
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php84);
$fixtures = [
    '', '<?php namespace A { class C { public int $x; function f() { return 1; } } }',
    '<?php namespace A; function f() {} function f() {}',
    '<?php $x = new class { function f() {} };',
    "<?php \$x='é😀'; function f( {", "<?php \x00\xff; \$x = ;",
    '<?php f(?, ...); $x = 1 |> f(...);',
    "<?php // x?>\r\nhtml<?= 'x' ?>",
];
mt_srand(43129);
$atoms = ['x', '$a', '1', "'", '"', '\\', "\n", "\r", '?', '>', '#', '[', ']', '/*', '*/', 'é', "\x00", ';', '(', ')'];
for ($i = 0; $i < 256; ++$i) {
    $source = '<?php ';
    for ($j = 0, $n = mt_rand(1, 64); $j < $n; ++$j) {
        $source .= $atoms[mt_rand(0, count($atoms) - 1)];
    }
    $fixtures[] = $source;
}
if ($mode === 'verify') {
    $cases = $nodes = $fallbacks = 0;
    $allKinds = array_map(static fn(NodeKind $k): string => $k->name, NodeKind::cases());
    foreach ([...$inputs, ...$fixtures] as $source) {
        $result = $parser->parse($source, $config);
        $queries = [...j43Requests(strlen($source), 16), [$allKinds, 0, PHP_INT_MAX], [$allKinds, 0, 0]];
        $expected = j43Consume($result->ast, $queries, 'reference');
        foreach (['array', 'fused', 'adaptive'] as $variant) {
            foreach ([1, 4, 32] as $batch) {
                foreach ([0, 1, 4096] as $cap) {
                    $stats = null;
                    $actual = j433Consume($result->ast, $queries, $variant, $batch, $cap, $stats);
                    if ($actual !== $expected || $stats['retained'] > $cap) {
                        throw new RuntimeException('Structural query or cap fallback mismatch');
                    }
                }
            }
        }
        if (j433Consume($result->ast, [], 'adaptive', 4) !== []) {
            throw new RuntimeException('Empty batch mismatch');
        }
        if ($result->ast !== null) {
            ++$fallbacks;
        }
        $nodes += array_sum(array_map('count', $expected[count($queries) - 2]));
        ++$cases;
    }
    echo json_encode(['cases' => $cases, 'occurrences' => $nodes, 'forced_cap_fallbacks' => $fallbacks], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$times = $hashes = [];
$accepted = 0;
$counts = [];
for ($round = -1; $round < 4; ++$round) {
    $accepted = 0;
    $counts = ['simple' => 0, 'fused' => 0, 'indexed' => 0, 'refused' => 0, 'retained' => 0];
    $hash = hash_init('sha256');
    $start = hrtime(true);
    foreach ($inputs as $id => $source) {
        $result = $parser->parse($source, $config);
        $accepted += (int) ($result->ast !== null && !$result->hasErrors());
        $queries = j43Requests(strlen($source), $requests);
        $stats = null;
        $output = j433Consume($result->ast, $queries, $mode, $batchSize, 4096, $stats);
        foreach ($stats as $key => $value) {
            $counts[$key] = $key === 'retained' ? max($counts[$key], $value) : $counts[$key] + $value;
        }
        hash_update($hash, serialize([$id, $output, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
        unset($result, $output, $queries);
    }
    if ($round >= 0) {
        $times[] = (hrtime(true) - $start) / 1e6;
        $hashes[] = hash_final($hash);
    }
}
if (count(array_unique($hashes)) !== 1) {
    throw new RuntimeException('Unstable query results');
}
sort($times, SORT_NUMERIC);
echo json_encode(['php' => PHP_VERSION, 'files' => count($inputs), 'bytes' => array_sum(array_map('strlen', $inputs)),
    'manifest' => hash_file('sha256', $manifest), 'accepted' => $accepted, 'digest' => $hashes[0],
    'mode' => $mode, 'requests' => $requests, 'batch_size' => $batchSize, 'stats' => $counts, 'p50_ms' => $times[1], 'p95_ms' => $times[3],
    'rss_bytes' => getrusage()['ru_maxrss'] * 1024], JSON_THROW_ON_ERROR), PHP_EOL;
