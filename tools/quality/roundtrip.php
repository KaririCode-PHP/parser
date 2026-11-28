<?php

declare(strict_types=1);

// Gate: nikic AST of the original == nikic AST of our PrettyPrinter output
// (positions, comments and Nop nodes ignored).
// Usage: php tools/quality/roundtrip.php [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Visitor\PrettyPrinter;

$strip = new class extends \PhpParser\NodeVisitorAbstract {
    public function leaveNode(\PhpParser\Node $node): ?int
    {
        return $node instanceof \PhpParser\Node\Stmt\Nop ? \PhpParser\NodeVisitor::REMOVE_NODE : null;
    }
};
$dump = static fn(array $ast): string => (new \PhpParser\NodeDumper())->dump((new \PhpParser\NodeTraverser($strip))->traverse($ast));
$np = nikic();
$kp = new PhpParser();
$pp = new PrettyPrinter();
$n = 0;
$equal = 0;
$bad = [];

foreach (corpus($argv[1] ?? null) as $f) {
    $src = (string) file_get_contents($f);
    try {
        $a = $np->parse($src) ?? [];
    } catch (Throwable) {
        continue;
    }
    ++$n;
    $printed = $pp->printFile($kp->parse($src, new ParseConfig(bind: false, typeCheck: false))->ast);
    try {
        $b = $np->parse($printed) ?? [];
    } catch (Throwable $e) {
        $bad[] = "{$f} :: reparse: {$e->getMessage()}";
        continue;
    }
    $dump($a) === $dump($b) ? ++$equal : ($bad[] = "{$f} :: AST differs");
}

printf("roundtrip: %d / %d files semantically equivalent after reprint\n", $equal, $n);
foreach (array_slice($bad, 0, 10) as $line) {
    echo "  {$line}\n";
}
exit($bad === [] ? 0 : 1);
