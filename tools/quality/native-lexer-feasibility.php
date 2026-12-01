<?php

declare(strict_types=1);

require __DIR__ . '/native-lexer-projection.php';

use KaririCode\Parser\Lexer\PhpLexer;

$mode = $argv[1] ?? 'census';
$root = $argv[2] ?? 'src';
$samples = (int) ($argv[3] ?? 10);
if (!in_array($mode, ['census', 'stream', 'native-raw', 'native-compact', 'native-hybrid'], true)
    || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid experiment arguments');
}
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable input');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$meta = ['mode' => $mode, 'php' => PHP_VERSION, 'files' => count($inputs),
    'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'diagnostic_only' => true];
if ($mode === 'census') {
    $fixtures = [
        'normal' => '<?php namespace A; class C { public int $x = 1; }',
        'unicode' => "<?php\n\$ação = 'é';\r\n",
        'mixed-html' => "html\r\n<?= 1 ?>\r\nend",
        'short-tag' => '<? echo 1; ?>',
        'interpolation' => '<?php echo "hello $name";',
        'heredoc' => "<?php\n\$x = <<<DOC\nhello\nDOC;\n",
        'yield-trivia' => '<?php yield /*comment*/ from $x;',
        'relative-name' => '<?php namespace\\foo();',
        'malformed-string' => "<?php 'unterminated",
        'malformed-comment' => '<?php /* unterminated',
        'large-integer' => '<?php 999999999999999999999999;',
        'bad-character' => "<?php \x01;",
        'variable-variable' => '<?php $$x;',
        'version-operators' => '<?php $x |> f(...);',
        'invalid-number' => '<?php 0x; 1e+;',
        'cast' => '<?php ( int )$x;',
        'asymmetric-visibility' => '<?php class C { public private(set) int $x; }',
    ];
    $results = [];
    foreach (['corpus' => $inputs, 'fixtures' => $fixtures] as $group => $sources) {
        $counts = ['equal' => 0, 'unsupported' => 0, 'different' => 0, 'lex_diagnostics' => 0];
        $reasons = [];
        $examples = [];
        foreach ($sources as $file => $source) {
            [$custom, $diagnostics] = customTokens($source);
            [$projected, $reason] = projectNative($source);
            if ($diagnostics !== []) {
                ++$counts['lex_diagnostics'];
            }
            if ($projected === null) {
                ++$counts['unsupported'];
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                $row = ['file' => $file, 'status' => 'unsupported', 'reason' => $reason];
            } elseif ($diagnostics !== [] || tokenDigest($custom) !== tokenDigest($projected)) {
                ++$counts['different'];
                $row = ['file' => $file, 'status' => 'different', 'diagnostics' => count($diagnostics),
                    'mismatch' => firstMismatch($custom, $projected)];
            } else {
                ++$counts['equal'];
                continue;
            }
            if (count($examples) < 40) {
                $examples[] = $row;
            }
        }
        arsort($reasons);
        $results[$group] = ['counts' => $counts, 'unsupported_reasons' => $reasons, 'examples' => $examples];
    }
    echo json_encode($meta + ['results' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$times = [];
$counts = [];
for ($sample = -2; $sample < $samples; ++$sample) {
    $count = 0;
    $fallback = 0;
    $packedBytes = 0;
    $start = hrtime(true);
    foreach ($inputs as $source) {
        if ($mode === 'stream') {
            foreach ((new PhpLexer())->tokens($source) as $token) {
                ++$count;
            }
        } elseif ($mode === 'native-raw') {
            $raw = PhpToken::tokenize($source);
            $count += count($raw);
            unset($raw);
        } elseif ($mode === 'native-compact') {
            $raw = PhpToken::tokenize($source);
            $buffer = '';
            foreach ($raw as $item) {
                $buffer .= pack('V3', $item->id, $item->pos, strlen($item->text));
            }
            $count += count($raw);
            $packedBytes += strlen($buffer);
            unset($raw, $buffer);
        } else {
            [$tokens, $reason] = projectNative($source);
            if ($tokens === null) {
                ++$fallback;
                foreach ((new PhpLexer())->tokens($source) as $token) {
                    ++$count;
                }
            } else {
                $count += count($tokens);
            }
            unset($tokens);
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($sample >= 0) {
        $times[] = $elapsed;
        $counts[] = [$count, $fallback, $packedBytes];
    }
}
sort($times, SORT_NUMERIC);
if (count(array_unique(array_map('serialize', $counts))) !== 1) {
    throw new RuntimeException('Unstable counts');
}
echo json_encode($meta + [
    'samples' => $samples, 'p50_ms' => $times[(int) ceil(0.5 * $samples) - 1],
    'p95_ms' => $times[(int) ceil(0.95 * $samples) - 1],
    'counts' => $counts[0], 'peak_php_bytes' => memory_get_peak_usage(true),
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
    'warning' => 'Raw and compact native counts include trivia; hybrid projection is not proven equivalent.',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
