<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\Php84CompatibilityRules;
use KaririCode\Parser\Parser\Php85CompatibilityRules;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;

$mode = $argv[1] ?? '';
$path = $argv[2] ?? '';
if (!in_array($mode, ['lex', 'cursor', 'syntax84', 'syntax85', 'syntax86', 'semantic84', 'compat', 'trace'], true)) {
    throw new InvalidArgumentException('Invalid profile mode');
}
$entries = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$sources = [];
$bytes = 0;
foreach ($entries as $entry) {
    $source = file_get_contents($entry['path']);
    if ($source === false || hash('sha256', $source) !== $entry['sha256']) {
        throw new RuntimeException('Manifest input changed');
    }
    $sources[$entry['id']] = $source;
    $bytes += strlen($source);
}
if ($sources === []) {
    throw new RuntimeException('Empty corpus');
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$lexer = new PhpLexer();
$version = match ($mode) {
    'syntax85' => PhpVersion::Php85,
    'syntax86', 'compat' => PhpVersion::Php86,
    default => PhpVersion::Php84,
};
$config = new ParseConfig(bind: $mode === 'semantic84', typeCheck: $mode === 'semantic84', targetVersion: $version);
$times = [];
$phaseRows = [];
$expected = null;
$rounds = $mode === 'trace' ? 1 : 8;
for ($sample = 0; $sample < $rounds; ++$sample) {
    $phases = [];
    $tokens = 0;
    $accepted = [];
    $diagnostics = 0;
    $start = hrtime(true);
    foreach ($sources as $id => $source) {
        if ($mode === 'lex') {
            foreach ($lexer->tokens($source) as $token) {
                $tokens += (int) ($token->kind !== TokenKind::Eof);
            }
        } elseif ($mode === 'cursor') {
            $cursor = new TokenCursor(generator: $lexer->tokens($source), retainHistory: false);
            while (!$cursor->isAtEnd()) {
                $tokens += (int) ($cursor->consume()->kind !== TokenKind::Eof);
            }
            unset($cursor);
        } else {
            $result = $parser->parse($source, $config);
            $accepted[$id] = !$result->hasErrors() && $result->ast !== null;
            $diagnostics += $result->diagnostics->count();
            if ($mode === 'compat' && $result->ast !== null) {
                $bag = new DiagnosticBag();
                $t = hrtime(true);
                Php84CompatibilityRules::check($result->ast, $bag, null);
                $phases['Standalone84'] = ($phases['Standalone84'] ?? 0.0) + (hrtime(true) - $t) / 1e6;
                $bag->clearCascade();
                $t = hrtime(true);
                Php85CompatibilityRules::check($result->ast, $bag, null);
                $phases['Standalone85'] = ($phases['Standalone85'] ?? 0.0) + (hrtime(true) - $t) / 1e6;
                $diagnostics += $bag->count();
                unset($bag);
            }
            foreach ($result->passTimings as $name => $time) {
                $phases[$name] = ($phases[$name] ?? 0.0) + $time;
            }
            unset($result);
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    $state = [$tokens, $accepted, $diagnostics];
    if ($expected !== null && $state !== $expected) {
        throw new RuntimeException('Unstable profile output');
    }
    $expected = $state;
    if ($sample >= 2 || $mode === 'trace') {
        $times[] = $elapsed;
        $phases['Residual'] = $elapsed - array_sum($phases);
        $phaseRows[] = $phases;
    }
}
sort($times, SORT_NUMERIC);
$report = [
    'mode' => $mode,
    'php' => PHP_VERSION,
    'manifest_sha256' => hash_file('sha256', $path),
    'files' => count($sources),
    'bytes' => $bytes,
    'tokens' => $expected[0],
    'accepted' => count(array_filter($expected[1])),
    'acceptance_digest' => hash('sha256', serialize($expected[1])),
    'diagnostics' => $expected[2],
    'p50_ms' => $times[(int) ceil(count($times) / 2) - 1],
    'p95_ms' => $times[count($times) - 1],
    'peak_rss_bytes' => getrusage()['ru_maxrss'] * 1024,
    'phase_samples_ms' => $phaseRows,
    'samples_ms' => $times,
];
echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
