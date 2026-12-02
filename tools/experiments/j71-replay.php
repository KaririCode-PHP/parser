<?php
declare(strict_types=1);

require $argv[1];

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

// Offline oracle: never use this table as a production cache or admission policy.
final class J71Replay
{
    public static array $tokens = [];
    public static array $records = [];
    public static string $mode = 'baseline';
    public static int $hits = 0;
    public static function load(string $source): ?array
    {
        if (!isset(self::$tokens[$source])) {
            return null;
        }
        ++self::$hits;
        if (self::$mode === 'reuse') {
            return self::$tokens[$source];
        }
        $out = [];
        foreach (self::$records[$source] as [$kind, $lexeme, $sl, $sc, $so, $el, $ec, $eo]) {
            $out[] = new Token($kind, $lexeme, new Span(new Position($sl, $sc, $so), new Position($el, $ec, $eo)));
        }
        return $out;
    }
}

$manifest = $argv[2];
$mode = $argv[3];
$verify = $argv[4] === 'verify';
if (!in_array($mode, ['baseline', 'reconstruct', 'reuse', 'native-raw', 'custom-raw'], true)) {
    throw new InvalidArgumentException('Invalid mode');
}
$inputs = [];
$bytes = 0;
$eligible = $tokens = 0;
$lexer = new PhpLexer();
foreach (json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) as $entry) {
    $source = file_get_contents($entry['path']);
    if ($source === false || hash('sha256', $source) !== $entry['sha256']) {
        throw new RuntimeException('Manifest mismatch');
    }
    $inputs[$entry['id']] = $source;
    $bytes += strlen($source);
    $bag = new DiagnosticBag();
    $all = iterator_to_array($lexer->tokens($source, $bag), false);
    if (strlen($source) > 65536 || count($all) > 16384 || !$bag->isEmpty()) {
        continue;
    }
    ++$eligible;
    $tokens += count($all);
    J71Replay::$tokens[$source] = $all;
    J71Replay::$records[$source] = array_map(static function (Token $t): array {
        $p = $t->span->start;
        $q = $t->span->end;
        return [$t->kind, $t->lexeme, $p->line, $p->column, $p->offset, $q->line, $q->column, $q->offset];
    }, $all);
}
if (!$inputs || !$eligible) {
    throw new RuntimeException('Empty workload');
}
J71Replay::$mode = $mode;
$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false, optimize: false, targetVersion: PhpVersion::Php84);
$times = $lexTimes = $parseTimes = [];
$digest = hash_init('sha256');
$counts = [];
for ($i = $verify ? 0 : -2; $i < ($verify ? 1 : 10); ++$i) {
    $n = $accepted = 0;
    $lexMs = $parseMs = 0.0;
    J71Replay::$hits = 0;
    $start = hrtime(true);
    foreach ($inputs as $id => $source) {
        if ($mode === 'native-raw') {
            $raw = PhpToken::tokenize($source);
            $n += count($raw);
            unset($raw);
            continue;
        }
        if ($mode === 'custom-raw') {
            $bag = new DiagnosticBag();
            $raw = iterator_to_array($lexer->tokens($source, $bag), false);
            $n += count($raw);
            unset($raw);
            continue;
        }
        $r = $parser->parse($source, $config);
        $accepted += (int) ($r->ast !== null && !$r->hasErrors());
        $lexMs += $r->passTimings['Lex'] ?? 0.0;
        $parseMs += $r->passTimings['Parse'] ?? 0.0;
        if ($verify) {
            hash_update($digest, serialize([$id, $r->ast, $r->diagnostics->all(), $r->diagnostics->isTruncated()]));
        }
        unset($r);
    }
    $ms = (hrtime(true) - $start) / 1e6;
    if (in_array($mode, ['baseline','reconstruct','reuse'], true) && ($accepted !== count($inputs) || J71Replay::$hits !== ($mode === 'baseline' ? 0 : $eligible))) {
        throw new RuntimeException('Unexpected admission or acceptance');
    }
    if ($i >= 0) {
        $times[] = $ms;
        $lexTimes[] = $lexMs;
        $parseTimes[] = $parseMs;
        $counts[] = [$accepted, $n, J71Replay::$hits];
    }
}
if (count(array_unique(array_map('serialize', $counts))) !== 1) {
    throw new RuntimeException('Unstable counts');
}
$sorted = $times;
sort($sorted, SORT_NUMERIC);
sort($lexTimes, SORT_NUMERIC);
sort($parseTimes, SORT_NUMERIC);
$mid = (int) ceil(count($sorted) / 2) - 1;
echo json_encode([
    'mode'=>$mode, 'php'=>PHP_VERSION, 'files'=>count($inputs), 'bytes'=>$bytes,
    'manifest'=>hash_file('sha256',$manifest), 'eligible'=>$eligible, 'eligible_tokens'=>$tokens,
    'counts'=>$counts[0], 'digest'=>$verify ? hash_final($digest) : null,
    'p50_ms'=>$sorted[$mid], 'p95_ms'=>$sorted[count($sorted)-1], 'samples_ms'=>$times,
    'lex_p50_ms'=>$lexTimes[$mid], 'parse_p50_ms'=>$parseTimes[$mid],
    'rss_bytes'=>getrusage()['ru_maxrss']*1024,
], JSON_THROW_ON_ERROR), PHP_EOL;
