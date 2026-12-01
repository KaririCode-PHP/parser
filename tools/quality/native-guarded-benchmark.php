<?php

declare(strict_types=1);

require __DIR__ . '/native-lexer-guarded.php';

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\ParseConfig;

$mode = $argv[1] ?? 'verify';
$root = $argv[2] ?? 'src';
$samples = (int) ($argv[3] ?? 10);
if (!in_array($mode, ['verify', 'lex-baseline', 'lex-guarded', 'parse-baseline', 'parse-guarded'], true) || $samples < 1 || $samples > 50) {
    throw new InvalidArgumentException('Invalid benchmark mode');
}
$inputs = [];
$manifest = [];
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
}
if ($inputs === []) {
    throw new RuntimeException('Empty corpus');
}
$fixtures = [
    'interpolation' => '<?php echo "hello $name";',
    'nested-interpolation' => '<?php echo "{$a["x"]}";',
    'interpolated-backtick' => '<?php $x = \x60echo $name\x60;',
    'binary-prefix' => "<?php b'abc'; B\"xyz\";",
    'real-cast' => '<?php (real)$x;',
    'void-cast' => '<?php (void)$x;',
    'casts' => '<?php ( INT )$x; (binary)$x; (double)$x;',
    'pipe' => '<?php $x |> f(...);',
    'overflow' => '<?php 9999999999999999999999999; 0xFFFFFFFFFFFFFFFFFFFFFFFF;',
    'malformed-numbers' => '<?php 0x; 0b102; 1e+; 0o8; 3__2;',
    'yield-from' => '<?php yield /*comment*/ from $a;',
    'name-boundary' => '<?php \a\\b; foo\1; namespace\foo();',
    'contextual-attribute' => '<?php ?->#[',
    'contextual-attribute-tail' => "<?php ??=?->#[\x00\x80)",
    'bad-byte' => "<?php \x01;",
    'unclosed-comment' => '<?php /* missing',
    'unclosed-string' => "<?php 'missing",
    'line-comment-cr' => "<?php // x\r\$a = 1;\n",
    'close-tag' => "<?php echo 1;?>\rhtml",
    'short-tag' => '<? echo 1; ?>',
    'mixed-html' => 'html <?= 1 ?>',
    'empty' => '',
    'space' => "<?php \r\n\t",
    'visibility' => '<?php class C { public private(set) int $x; public(SET) int $y; }',
    'unicode' => "<?php \$ação = 'é';\r\n",
    'heredoc' => "<?php\n\$x = <<<DOC\nhello\nDOC;\n",
    'nowdoc' => "<?php\n\$x = <<<'DOC'\nhello\nDOC;\n",
    'long-comment' => '<?php /*' . str_repeat("x\n", 100000) . '*/ 1;',
    'long-string' => "<?php '" . str_repeat('a', 200000) . "';",
    'long-source-fallback' => '<?php /*' . str_repeat('x', 1_048_576) . '*/',
];
$fixtures['interpolated-backtick'] = str_replace('\x60', chr(96), $fixtures['interpolated-backtick']);
$meta = ['php' => PHP_VERSION, 'files' => count($inputs), 'bytes' => array_sum(array_map('strlen', $inputs)),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)), 'diagnostic_only' => true];
if ($mode === 'verify') {
    // Lexical differential, not executing generated PHP. Includes malformed
    // adjacent lexemes and arbitrary bytes; seeds are reproducible.
    $atoms = ['foo', 'yield', 'from', 'public', '(set)', '\\', '$', '$x', '0x', '0b', '1e+', '123',
        '0.5', '.5', '_', '?>', '<?php', '/*', '*/', '//', '#', '#[', '\'', '"', chr(96), 'b', 'B',
        ' ', "\t", "\r", "\n", "\x80", "\x00", '?->', '??=', '...', '|>', '<', '>', '/', '(', ')', ';'];
    $fuzz = [];
    mt_srand(2718);
    for ($n = 0; $n < 2500; ++$n) {
        $source = '<?php ';
        for ($j = 0, $count = mt_rand(1, 24); $j < $count; ++$j) {
            $source .= $atoms[mt_rand(0, count($atoms) - 1)];
        }
        $fuzz['atoms-' . $n] = $source;
    }
    mt_srand(20261129);
    for ($n = 0; $n < 500; ++$n) {
        $source = '<?php ';
        for ($j = 0, $count = mt_rand(1, 50); $j < $count; ++$j) {
            $source .= chr(mt_rand(0, 255));
        }
        $fuzz['bytes-' . $n] = $source;
    }
    $results = [];
    $mismatches = [];
    foreach (['corpus' => $inputs, 'fixtures' => $fixtures, 'fuzz' => $fuzz] as $group => $sources) {
        $counts = ['exact' => 0, 'fallback' => 0, 'mismatch' => 0];
        $reasons = [];
        foreach ($sources as $name => $source) {
            [$custom, $diagnostics] = customTokens($source);
            [$tokens, $reason] = GuardedNativeProjection::project($source);
            if ($tokens === null) {
                ++$counts['fallback'];
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            } elseif ($diagnostics !== [] || tokenDigest($tokens) !== tokenDigest($custom)) {
                ++$counts['mismatch'];
                if (count($mismatches) < 30) {
                    $mismatches[] = ['group' => $group, 'file' => $name,
                        'source_hex' => $group === 'corpus' ? null : bin2hex(substr($source, 0, 256)),
                        'diagnostics' => count($diagnostics), 'first_mismatch' => firstMismatch($custom, $tokens)];
                }
            } else {
                ++$counts['exact'];
            }
        }
        arsort($reasons);
        $results[$group] = ['counts' => $counts, 'fallback_reasons' => $reasons];
    }
    echo json_encode($meta + ['results' => $results, 'mismatches' => $mismatches], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($mismatches === [] ? 0 : 1);
}

$GLOBALS['guardedNativeExperiment'] = str_ends_with($mode, '-guarded');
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
        } else {
            $tokens = $GLOBALS['guardedNativeExperiment'] ? guardedTokens($source) : (new PhpLexer())->tokens($source);
            foreach ($tokens as $token) {
                ++$count;
            }
        }
    }
    if ($sample >= 0) {
        $times[] = (hrtime(true) - $start) / 1e6;
        $counts[] = $count;
    }
}
if (count(array_unique($counts)) !== 1) {
    throw new RuntimeException('Unstable output');
}
sort($times, SORT_NUMERIC);
echo json_encode($meta + ['mode' => $mode, 'identity_digest' => $identity, 'count' => $counts[0],
    'samples' => $samples, 'p50_ms' => $times[(int) ceil($samples * .5) - 1],
    'p95_ms' => $times[(int) ceil($samples * .95) - 1],
    'peak_rss_bytes' => (getrusage()['ru_maxrss'] ?? 0) * 1024,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
