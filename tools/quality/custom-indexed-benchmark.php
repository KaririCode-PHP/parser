<?php

declare(strict_types=1);

require __DIR__ . '/native-token-buffer.php';
require __DIR__ . '/native-lexer-guarded.php';

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\ParseConfig;

$mode = $argv[1] ?? 'qualify';
$root = $argv[2] ?? 'src';
$manifestPath = $argv[3] ?? 'build/native-buffer/qualification.json';
$samples = (int) ($argv[4] ?? 10);
if (!in_array($mode, ['qualify', 'lex-baseline', 'lex-eager', 'lex-packed', 'records-only',
    'lex-direct', 'parse-baseline', 'parse-eager', 'parse-packed', 'parse-direct', 'parse-indexed', 'parse-forward', 'parse-guarded-indexed', 'parse-custom-indexed', 'parse-custom-forward'], true) || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid mode');
}
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus file');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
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
    'large-hex' => '<?php 0xffffffffffffffffffffffff;',
    'bad-character' => "<?php \x01;",
    'variable-variable' => '<?php $$x;',
    'version-operators' => '<?php $x |> f(...);',
    'invalid-number' => '<?php 0x; 1e+;',
    'cast' => '<?php ( int )$x;',
    'real-cast' => '<?php (real)$x;',
    'void-cast' => '<?php (void)$x;',
    'asymmetric-visibility' => '<?php class C { public private(set) int $x; }',
    'cr-close-tag' => "<?php echo 1;?>\rhtml",
    'empty' => '',
    'whitespace' => "<?php\r\n\t  ",
    'pfa' => '<?php f(?, ...);',
    'operator-separation' => '<?php $x | > $y;',
    'binary-quoted' => "<?php b'abc';",
    'malformed-adjacency' => '<?php 0b102; 12foo; \a\\b;',
    'long-comment' => '<?php /*' . str_repeat("x\n", 20000) . '*/ 1;',
];
$meta = ['php' => PHP_VERSION, 'files' => count($inputs),
    'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'diagnostic_only' => true];
if ($mode === 'qualify') {
    $allowed = ['eager' => [], 'packed' => [], 'direct' => []];
    $counts = [];
    $examples = [];
    $packedBytes = 0;
    foreach (['corpus' => $inputs, 'fixtures' => $fixtures] as $group => $sources) {
        foreach ($sources as $name => $source) {
            [$baseline, $diagnostics] = customTokens($source);
            [$eager, $eagerReason] = projectNative($source);
            [$buffer, $packedReason] = normalizedRecords($source);
            $packed = $buffer === null ? null : iterator_to_array(materializeRecords($source, $buffer), false);
            $direct = $eager === null ? null : iterator_to_array(directNativeTokens($source), false);
            $expected = tokenDigest($baseline);
            foreach (['eager' => [$eager, $eagerReason], 'packed' => [$packed, $packedReason], 'direct' => [$direct, $eagerReason]] as $format => [$tokens, $reason]) {
                $status = $tokens === null ? 'fallback' : ($diagnostics === [] && tokenDigest($tokens) === $expected ? 'exact' : 'mismatch');
                $counts[$group][$format][$status] = ($counts[$group][$format][$status] ?? 0) + 1;
                if ($status === 'exact') {
                    $allowed[$format][hash('sha256', $source)] = true;
                    if ($group === 'corpus' && $format === 'packed') {
                        $packedBytes += strlen($buffer);
                    }
                } else {
                    $examples[$group][$format][] = ['file' => $name, 'status' => $status,
                        'reason' => $reason, 'diagnostics' => count($diagnostics),
                        'first_mismatch' => $tokens === null ? null : firstMismatch($baseline, $tokens)];
                }
            }
        }
    }
    $report = $meta + ['counts' => $counts, 'examples' => $examples, 'packed_bytes_qualified_corpus' => $packedBytes,
        'qualification' => 'offline exact-token oracle; not a deployable eligibility rule',
        'allowed' => $allowed];
    file_put_contents($manifestPath, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    unset($report['allowed']);
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$qualification = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
foreach (['php', 'corpus_digest', 'files', 'bytes'] as $key) {
    if ($qualification[$key] !== $meta[$key]) {
        throw new RuntimeException('Qualification mismatch: ' . $key);
    }
}
$kind = $mode === 'records-only' ? 'packed' : substr($mode, strpos($mode, '-') + 1);
$GLOBALS['nativeExperimentMode'] = $kind;
$GLOBALS['nativeExperimentQualified'] = $qualification['allowed'][in_array($kind, ['indexed', 'forward'], true) ? 'eager' : $kind] ?? [];
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false);
$parse = str_starts_with($mode, 'parse-');
$identity = null;
if ($parse) {
    $hash = hash_init('sha256');
    foreach ([$inputs, $fixtures] as $sources) {
        foreach ($sources as $name => $source) {
            $result = $parser->parse($source, $config);
            hash_update($hash, serialize([$name, $result->ast, $result->diagnostics->all()]));
        }
    }
    $identity = hash_final($hash);
}
$times = [];
$counts = [];
for ($sample = -2; $sample < $samples; ++$sample) {
    $count = 0;
    $start = hrtime(true);
    foreach ($inputs as $source) {
        if ($parse) {
            $result = $parser->parse($source, $config);
            $count += (int) ($result->ast !== null && !$result->hasErrors());
            unset($result);
        } elseif ($mode === 'records-only') {
            if (isset($GLOBALS['nativeExperimentQualified'][hash('sha256', $source)])) {
                [$buffer, $reason] = normalizedRecords($source);
                if ($buffer === null) {
                    throw new RuntimeException('Qualified source no longer maps');
                }
                $count += intdiv(strlen($buffer), RECORD_BYTES);
            } else {
                foreach ((new PhpLexer())->tokens($source) as $token) {
                    ++$count;
                }
            }
        } else {
            foreach (experimentalTokens($source) as $token) {
                ++$count;
            }
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($sample >= 0) {
        $times[] = $elapsed;
        $counts[] = $count;
    }
}
if (count(array_unique($counts)) !== 1) {
    throw new RuntimeException('Unstable output count');
}
sort($times, SORT_NUMERIC);
echo json_encode($meta + ['mode' => $mode, 'samples' => $samples,
    'identity_digest' => $identity, 'count' => $counts[0],
    'p50_ms' => $times[(int) ceil(0.5 * $samples) - 1],
    'p95_ms' => $times[(int) ceil(0.95 * $samples) - 1],
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
    'peak_php_bytes' => memory_get_peak_usage(true),
    'qualification' => 'offline exact-token oracle; no production compatibility claim',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
