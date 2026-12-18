<?php

declare(strict_types=1);

// Mutation benchmark for error recovery (ADR-002 (Consequences, measured)).
// One seeded single-token edit per file (delete / insert / replace); only
// mutants rejected by nikic/php-parser are kept. Reports detection,
// reported error locations (distinct lines), localisation of the first
// error and declaration retention, for the default recovery and for
// panic mode only (errorBudget 0). nikic's Collecting error handler is
// an external reference for the error-location count.
// Usage: php tools/quality/recovery.php [sample=600] [seed=20260929] [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\Node as K;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$showMissed = \in_array('--show-missed', $argv, true);
$args       = array_values(array_filter($argv, static fn(string $a): bool => !str_starts_with($a, '--')));
$sample     = (int) ($args[1] ?? 600);
$seed       = (int) ($args[2] ?? 20260929);
mt_srand($seed);
$files = corpus($args[3] ?? null);
$missed = [];
shuffle($files);

$pool = [';', ',', ')', '(', '}', '{', ']', '=', '->', '$x', 'if', 'function', '+'];
$skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];
$declKinds = ['Class_', 'Interface_', 'Trait_', 'Enum_', 'Function_', 'Method', 'Property', 'ClassConstant', 'EnumCase'];
$decls = static function (?K $n) use (&$decls, $declKinds): int {
    if ($n === null) {
        return 0;
    }
    $c = \in_array($n->kind()->name, $declKinds, true) ? 1 : 0;
    foreach ($n->children() as $ch) {
        $c += $decls($ch);
    }

    return $c;
};

pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): never {
    throw new RuntimeException('timeout (5 s)');
});

$np = nikic();
$kp = new PhpParser();
$clean = new ParseConfig(bind: false, typeCheck: false);
$configs = ['ours' => $clean, 'panic' => new ParseConfig(bind: false, typeCheck: false, errorBudget: 0)];
$stats = ['tried' => 0, 'valid' => 0, 'mutants' => 0, 'crash' => [], 'nikicLocs' => [], 'nikicGaveUp' => 0];
$per = [];

foreach ($files as $f) {
    if ($stats['mutants'] >= $sample) {
        break;
    }
    $src    = (string) file_get_contents($f);
    $tokens = PhpToken::tokenize($src);
    $cands  = array_keys(array_filter($tokens, static fn(PhpToken $t): bool => !\in_array($t->id, $skip, true)));
    if ($cands === []) {
        continue;
    }
    ++$stats['tried'];
    $k  = $cands[mt_rand(0, \count($cands) - 1)];
    $op = ['delete', 'insert', 'replace'][mt_rand(0, 2)];
    $ins = $pool[mt_rand(0, \count($pool) - 1)];
    $parts = array_map(static fn(PhpToken $t): string => $t->text, $tokens);
    $parts[$k] = match ($op) {
        'delete' => '', 'insert' => " {$ins} " . $parts[$k], 'replace' => " {$ins} ",
    };
    $mutant = implode('', $parts);
    $line   = $tokens[$k]->line;

    try {
        $np->parse($mutant);
        ++$stats['valid'];

        continue; // the edit kept the file valid
    } catch (\PhpParser\Error) {
    }
    ++$stats['mutants'];

    $handler = new \PhpParser\ErrorHandler\Collecting();
    try {
        $np->parse($mutant, $handler);
        $stats['nikicLocs'][] = \count(array_unique(array_map(static fn(\PhpParser\Error $e): int => $e->getStartLine(), $handler->getErrors())));
    } catch (\PhpParser\Error) {
        $stats['nikicLocs'][] = max(1, \count($handler->getErrors())); // gave up after the first error
        ++$stats['nikicGaveUp'];
    }

    $original = $decls($kp->parse($src, $clean)->ast);

    foreach ($configs as $name => $config) {
        try {
            pcntl_alarm(5);
            $r = $kp->parse($mutant, $config);
            pcntl_alarm(0);
        } catch (Throwable $e) {
            pcntl_alarm(0);
            $stats['crash'][] = "{$name} {$f} ({$op} '{$ins}' L{$line}): " . $e::class . ': ' . substr($e->getMessage(), 0, 90) . ' @' . basename($e->getFile()) . ':' . $e->getLine();

            continue;
        }
        $errors = $r->diagnostics->errors();
        $lines  = array_unique(array_map(static fn($d): int => $d->span->start->line, $errors));
        $first  = $errors[0]->span->start->line ?? null;
        $per[$name]['detected'][]  = $errors !== [] ? 1 : 0;
        if ($errors === [] && $name === 'ours') {
            $missed[] = sprintf("%s:%d %s '%s' → %s", basename($f), $line, $op, $ins, trim(explode("\n", $mutant)[$line - 1] ?? ''));
        }
        $per[$name]['locations'][] = \count($lines);
        $per[$name]['local'][]     = $first !== null && abs($first - $line) <= 1 ? 1 : 0;
        $per[$name]['retained'][]  = $original === 0 ? 1.0 : min(1.0, $decls($r->ast) / $original);
        $per[$name]['byOp'][$op][] = \count($lines);
    }
}

$mean = static fn(array $xs): float => $xs === [] ? 0.0 : array_sum($xs) / \count($xs);
$pct  = static fn(array $xs): string => sprintf('%.1f%%', 100 * $mean($xs));
$one  = static fn(array $xs): string => sprintf('%.1f%%', $xs === [] ? 0 : 100 * \count(array_filter($xs, static fn(int $x): bool => $x === 1)) / \count($xs));

printf("recovery: %d invalid mutants (seed %d) from %d edited files; %d edits left the file valid and were skipped\n", $stats['mutants'], $seed, $stats['tried'], $stats['valid']);
printf("  crashes/timeouts: %d\n", \count($stats['crash']));
foreach (array_slice($stats['crash'], 0, 8) as $c) {
    echo "    {$c}\n";
}
foreach ($per as $name => $p) {
    printf(
        "  %-5s detected %s | error lines/file mean %.2f, exactly one %s | first error within ±1 line %s | declarations kept %s\n",
        $name,
        $pct($p['detected']),
        $mean($p['locations']),
        $one($p['locations']),
        $pct($p['local']),
        $pct($p['retained']),
    );
}
printf("  nikic error lines/file mean %.2f, exactly one %s, gave up in %d (Collecting handler, reference)\n", $mean($stats['nikicLocs']), $one($stats['nikicLocs']), $stats['nikicGaveUp']);
if ($showMissed) {
    echo "  undetected invalid mutants:\n";
    foreach ($missed as $m) {
        echo '    ' . substr($m, 0, 150) . "\n";
    }
}
foreach ($per['ours']['byOp'] ?? [] as $op => $locs) {
    printf("  ours by edit %-7s n=%-4d error lines mean %.2f\n", $op, \count($locs), $mean($locs));
}
