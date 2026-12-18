<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/g7-candidates.php';

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

function editTrace(string $initial, int $seed): array
{
    mt_srand($seed);
    $source = $initial;
    $trace = [];
    $atoms = ['', ';', '{', '}', '/*', '*/', '//', '"', "'", '?>', '<?php ', "\n", "\r\n", 'é', '😀', '$x', 'true', 'null', '12345', '\\missing()'];
    for ($i = 0; $i < 16; ++$i) {
        $start = mt_rand(0, strlen($source));
        $length = min(mt_rand(0, 8), strlen($source) - $start);
        $removed = substr($source, $start, $length);
        $text = $atoms[mt_rand(0, count($atoms) - 1)];
        $trace[] = [$start, $start + $length, $text];
        $source = applyEdit($source, $start, $start + $length, $text);
        if ($i % 2 === 0) {
            $trace[] = [$start, $start + strlen($text), $removed];
            $source = applyEdit($source, $start, $start + strlen($text), $removed);
        }
    }

    return $trace;
}

function corpusSeeds(string $root, string $label): array
{
    $files = array_values(array_filter(corpus($root), static fn(string $p): bool => filesize($p) >= 200 && filesize($p) <= 12000));
    $out = [];
    if (count($files) < 8) {
        throw new RuntimeException('Insufficient corpus: ' . $label);
    }
    for ($i = 0; $i < 8; ++$i) {
        $path = $files[intdiv($i * (count($files) - 1), 7)];
        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Cannot read corpus');
        }
        $out[$label . '/' . substr($path, strlen($root) + 1)] = $source;
    }

    return $out;
}

function rangeIdentity($result, string $source): string
{
    $bridge = new LspDiagnosticBridge();
    $ranges = [];
    foreach (PositionEncoding::cases() as $encoding) {
        $ranges[] = $bridge->toLsp($result->diagnostics, $source, $encoding);
    }

    return serialize($ranges);
}

$mode = $argv[1] ?? 'verify';
if (!in_array($mode, ['verify', 'reference', 'candidate'], true)) {
    throw new InvalidArgumentException('Expected verify, reference or candidate');
}
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86);
$seeds = [
    'assignments' => "<?php\n\$a = 123;\n\$b = 456;\necho \$a;",
    'classes' => "<?php\nclass A { function f(){ return 123; } }\nclass B { function g(){ return 'é😀'; } }\n",
    'same-line' => "<?php\nfunction a(){return 123;} function b(){return 456;}\n",
    'heredoc' => "<?php\n\$a = 1;\n\$s = <<<TXT\nhello; world\nTXT;\necho \$s;",
    'nowdoc' => "<?php\n\$a = 1;\n\$s = <<<'TXT'\nhello; world\nTXT;\necho \$s;",
    'html' => "<?php \$a = 1; ?>hello; world<?php echo \$a;",
    'interpolation' => '<?php $a = 1; $s = "{$a}; world"; echo $s;',
    'crlf' => "<?php\nfunction a(){return 'é';}\r\nfunction b(){return '😀';}\r\n",
    'semantic-chain' => '<?php ' . effectCorpus(4, 16, '1234'),
    'semantic-cycle' => '<?php function a(){return \b();} function b(){return \a();} function c(){return true;}',
    'namespace' => '<?php namespace A; use B\C; function f(){return new C();}',
    'invalid' => '<?php function a( { return ;',
];
$root = dirname(__DIR__, 2);
$seeds += corpusSeeds($root . '/src', 'kariri');
$seeds += corpusSeeds($root . '/vendor/nikic/php-parser/lib', 'nikic');
$hash = hash_init('sha256');
$stats = ['edits' => 0, 'lex_hits' => 0, 'lex_fallbacks' => 0, 'region_hits' => 0, 'region_fallbacks' => 0, 'semantic_certified' => 0, 'semantic_refused' => 0, 'summary_retained' => 0, 'summary_recomputed' => 0];
$started = hrtime(true);
foreach ($seeds as $label => $initial) {
    $seed = 712031 + $stats['edits'];
    $source = $initial;
    $trace = editTrace($initial, $seed);
    // Directed semantic edits guarantee positive reuse, invalidation and reset,
    // in addition to adversarial random edit/undo sequences.
    if ($label === 'semantic-chain') {
        $offset = strpos($initial, '1234');
        if ($offset === false) {
            throw new RuntimeException('Missing leaf');
        }
        $trace = [[$offset, $offset + 4, 'true'], [$offset, $offset + 4, 'null'], [$offset, $offset + 4, '$x()'], [$offset, $offset + 4, '1234'], ...$trace];
    }
    $lex = $mode === 'reference' ? null : new LexicalRestartSlice($source);
    $region = $mode === 'reference' ? null : new RegionSession($parser, $config, $source);
    $old = DependencySnapshot::capture($source);
    $entries = $mode === 'reference' || $old === null ? [] : (new IncrementalEffects($old))->complete();
    foreach ($trace as $i => [$a, $b, $replacement]) {
        $source = applyEdit($source, $a, $b, $replacement);
        try {
            $tokens = $lex === null ? fullLex($source) : $lex->edit($a, $b, $replacement);
            $result = $region === null ? $parser->parse($source, $config) : $region->edit($a, $b, $replacement, $tokens);
            $new = DependencySnapshot::capture($source, $result);
            $values = [];
            if ($new === null) {
                ++$stats['semantic_refused'];
                $entries = [];
            } else {
                ++$stats['semantic_certified'];
                if ($mode === 'reference') {
                    $values = fullEffects($new->unit);
                } elseif ($old === null) {
                    $engine = new IncrementalEffects($new);
                    $entries = $engine->complete();
                    $stats['summary_recomputed'] += $engine->computed;
                    $values = incrementalValues($entries);
                } else {
                    [$entries, $retained, $computed] = updateEffects($old, $new, $entries);
                    $stats['summary_retained'] += $retained;
                    $stats['summary_recomputed'] += $computed;
                    $values = incrementalValues($entries);
                }
            }
            $old = $new;
            $observed = [lexicalIdentity($tokens), syntaxIdentity($result), rangeIdentity($result, $source), $values];
            if ($mode === 'verify') {
                $expected = $parser->parse($source, $config);
                $expectedSnapshot = DependencySnapshot::capture($source, $expected);
                if (($new === null) !== ($expectedSnapshot === null)) {
                    throw new RuntimeException('Semantic admission mismatch');
                }
                $reference = [lexicalIdentity(fullLex($source)), syntaxIdentity($expected), rangeIdentity($expected, $source), $expectedSnapshot === null ? [] : fullEffects($expectedSnapshot->unit)];
                foreach ($observed as $channel => $value) {
                    if ($value !== $reference[$channel]) {
                        throw new RuntimeException('Differential channel ' . $channel . ' mismatch');
                    }
                }
            }
            hash_update($hash, serialize([$label, $i, $observed]));
            ++$stats['edits'];
        } catch (Throwable $error) {
            fwrite(STDERR, json_encode(['fixture' => $label, 'seed' => $seed, 'edit' => $i, 'initial_b64' => base64_encode($initial), 'trace' => array_map(static fn(array $e): array => [$e[0], $e[1], base64_encode($e[2])], array_slice($trace, 0, $i + 1)), 'source_b64' => base64_encode($source), 'error' => $error->getMessage()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
            throw $error;
        }
    }
    if ($lex !== null && $region !== null) {
        $stats['lex_hits'] += $lex->restarts;
        $stats['lex_fallbacks'] += $lex->fallbacks;
        $stats['region_hits'] += $region->hits;
        $stats['region_fallbacks'] += $region->fallbacks;
    }
    unset($lex, $region, $old, $new, $entries, $result, $tokens, $observed, $reference, $expected);
}
echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'fixtures' => count($seeds), 'digest' => hash_final($hash), 'stats' => $stats, 'elapsed_ms' => (hrtime(true) - $started) / 1e6, 'peak_php_bytes' => memory_get_peak_usage(true), 'peak_rss_kib' => getrusage()['ru_maxrss']], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
