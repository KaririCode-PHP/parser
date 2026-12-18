<?php

declare(strict_types=1);

// Gate: valid real-world PHP must parse with no diagnostic and no ErrorNode.
// --semantic also runs Bind + TypeCheck (warnings are counted, not failed).
// Usage: php tools/quality/corpus-parse.php [--semantic] [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

$hasError = static function (Node $n) use (&$hasError): bool {
    if ($n instanceof ErrorNode) {
        return true;
    }
    foreach ($n->children() as $c) {
        if ($hasError($c)) {
            return true;
        }
    }

    return false;
};

$semantic = \in_array('--semantic', $argv, true);
$args     = array_values(array_filter($argv, static fn(string $a): bool => !str_starts_with($a, '--')));
$parser   = $semantic ? new PhpParser(new NameBinder(), new PhpTypeChecker()) : new PhpParser();
$config   = $semantic ? new ParseConfig() : new ParseConfig(bind: false, typeCheck: false);
$ok = 0;
$bytes = 0;
$seconds = 0.0;
$failures = [];
$warnings = 0;
$files = corpus($args[1] ?? null);

foreach ($files as $f) {
    $src = (string) file_get_contents($f);
    $bytes += strlen($src);
    $t0 = hrtime(true);
    $r = $parser->parse($src, $config);
    $warnings += \count($r->diagnostics->all()) - \count($r->diagnostics->errors());
    $seconds += (hrtime(true) - $t0) / 1e9;
    $errors = $r->diagnostics->errors();

    if ($errors === [] && ($r->ast === null || !$hasError($r->ast))) {
        ++$ok;
        continue;
    }
    $failures[] = $f . ' :: ' . ($errors[0]->message ?? 'ErrorNode in AST');
}

printf("corpus-parse%s: %d / %d files without errors | %.1f MB in %.2f s (%.2f MB/s) | non-error diagnostics: %d\n", $semantic ? ' --semantic' : '', $ok, count($files), $bytes / 1e6, $seconds, $bytes / 1e6 / max($seconds, 1e-9), $warnings);
foreach (array_slice($failures, 0, 10) as $line) {
    echo "  {$line}\n";
}
exit($failures === [] ? 0 : 1);
