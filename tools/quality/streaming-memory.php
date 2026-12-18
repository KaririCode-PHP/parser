<?php

declare(strict_types=1);

// Run each mode in a separate PHP process to avoid allocator/cache carry-over.
// Usage: php tools/quality/streaming-memory.php history|window|parse [statements]
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Token\TokenCursor;

$mode = $argv[1] ?? 'window';
$count = filter_var($argv[2] ?? '50000', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500000]]);
if ($count === false || !in_array($mode, ['history', 'window', 'parse'], true)) {
    fwrite(STDERR, "Usage: streaming-memory.php history|window|parse [1..500000]\n");
    exit(2);
}

$source = '<?php ' . str_repeat('echo $value + 1;', $count);
$hash = hash_init('sha256');
$tokens = 0;
$maxBuffered = 0;
gc_collect_cycles();
memory_reset_peak_usage();
$baseline = memory_get_usage();
$allocatedBaseline = memory_get_usage(true);
$start = hrtime(true);

if ($mode === 'parse') {
    $result = (new PhpParser())->parse($source);
    if ($result->ast === null || $result->hasErrors() || count($result->ast->children()) !== $count) {
        throw new RuntimeException('Unexpected parse result');
    }
} else {
    $cursor = new TokenCursor(generator: (new PhpLexer())->tokens($source), retainHistory: $mode === 'history');
    while (!$cursor->isAtEnd()) {
        $token = $cursor->consume();
        hash_update($hash, serialize([$token->kind->name, $token->lexeme, $token->span->start->offset, $token->span->end->offset]));
        ++$tokens;
        $maxBuffered = max($maxBuffered, $cursor->bufferedCount());
    }
}

$elapsedMs = (hrtime(true) - $start) / 1e6;
$peak = memory_get_peak_usage();
$allocatedPeak = memory_get_peak_usage(true);
// Linux getrusage reports ru_maxrss in KiB, including the process startup.
$usage = PHP_OS_FAMILY === 'Linux' ? getrusage() : false;
$peakRssBytes = is_array($usage) && isset($usage['ru_maxrss']) ? $usage['ru_maxrss'] * 1024 : null;
echo json_encode([
    'php' => PHP_VERSION,
    'mode' => $mode,
    'statements' => $count,
    'sourceBytes' => strlen($source),
    'tokens' => $mode === 'parse' ? null : $tokens,
    'tokenDigest' => $mode === 'parse' ? null : hash_final($hash),
    'maxBufferedTokens' => $mode === 'parse' ? null : $maxBuffered,
    'baselineBytes' => $baseline,
    'peakBytes' => $peak,
    'peakDeltaBytes' => $peak - $baseline,
    'allocatedPeakDeltaBytes' => $allocatedPeak - $allocatedBaseline,
    'peakRssBytes' => $peakRssBytes,
    'elapsedMs' => $elapsedMs,
], JSON_THROW_ON_ERROR), "\n";
