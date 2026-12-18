<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Enum\TokenKind;

$mode = $argv[1] ?? 'syntax';
$root = $argv[2] ?? 'src';
$samples = filter_var($argv[3] ?? '20', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
if (!in_array($mode, ['lex', 'cursor', 'syntax', 'semantic', 'warm-cache'], true) || $samples === false) {
    throw new InvalidArgumentException('Usage: parser-profile.php lex|cursor|syntax|semantic|warm-cache [corpus] [1..100 samples]');
}
$inputs = [];
$manifest = [];
$bytes = 0;
foreach (corpus($root) as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Unreadable corpus file');
    }
    $inputs[$file] = $source;
    $manifest[] = [$file, hash('sha256', $source)];
    $bytes += strlen($source);
}
if ($inputs === [] || $bytes === 0) {
    throw new RuntimeException('Empty corpus');
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker(), new AstCache(count($inputs)));
$config = new ParseConfig(bind: $mode === 'semantic', typeCheck: $mode === 'semantic', optimize: $mode === 'warm-cache');
$lexer = new PhpLexer();
$times = [];
$passes = [];
$counts = [];
$acceptance = null;
for ($sample = -2; $sample < $samples; ++$sample) {
    $totalPasses = [];
    $accepted = [];
    $tokens = 0;
    $start = hrtime(true);
    foreach ($inputs as $source) {
        if ($mode === 'lex') {
            foreach ($lexer->tokens($source) as $token) {
                if ($token->kind !== TokenKind::Eof) {
                    ++$tokens;
                }
            }
        } elseif ($mode === 'cursor') {
            $cursor = new TokenCursor(generator: $lexer->tokens($source), retainHistory: false);
            while (!$cursor->isAtEnd()) {
                $token = $cursor->consume();
                if ($token->kind !== TokenKind::Eof) {
                    ++$tokens;
                }
            }
            unset($cursor);
        } else {
            $result = $parser->parse($source, $config);
            $accepted[] = !$result->hasErrors() && $result->ast !== null;
            foreach ($result->passTimings as $pass => $ms) {
                $totalPasses[$pass] = ($totalPasses[$pass] ?? 0.0) + $ms;
            }
            unset($result);
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($acceptance !== null && $accepted !== $acceptance) {
        throw new RuntimeException('Unstable acceptance');
    }
    $acceptance = $accepted;
    if ($sample >= 0) {
        $times[] = $elapsed;
        $counts[] = $tokens;
        $totalPasses['Residual'] = $elapsed - array_sum($totalPasses);
        foreach ($totalPasses as $pass => $ms) {
            $passes[$pass][] = $ms;
        }
    }
}
$percentile = static function (array $values, float $p): float {
    sort($values, SORT_NUMERIC);

    return $values[(int) ceil($p * count($values)) - 1];
};
$summary = [];
foreach ($passes as $pass => $values) {
    $summary[$pass] = ['p50_ms' => $percentile($values, 0.5), 'p95_ms' => $percentile($values, 0.95)];
}
if (count(array_unique($counts)) !== 1) {
    throw new RuntimeException('Unstable token count');
}
$usage = getrusage();
echo json_encode([
    'mode' => $mode, 'php' => PHP_VERSION,
    'revision' => trim((string) shell_exec('git rev-parse HEAD')),
    'corpus_digest' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
    'files' => count($inputs), 'bytes' => $bytes,
    'acceptance_digest' => $acceptance === [] ? null : hash('sha256', json_encode($acceptance, JSON_THROW_ON_ERROR)),
    'accepted' => $acceptance === [] ? null : count(array_filter($acceptance)),
    'tokens' => in_array($mode, ['lex', 'cursor'], true) ? $counts[0] : null,
    'samples_ms' => $times, 'p50_ms' => $percentile($times, 0.5), 'p95_ms' => $percentile($times, 0.95),
    'passes' => $summary,
    'peak_php_bytes' => memory_get_peak_usage(true),
    'peak_rss_bytes' => PHP_OS_FAMILY === 'Linux' && isset($usage['ru_maxrss']) ? $usage['ru_maxrss'] * 1024 : null,
    'diagnostic_only' => true,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
