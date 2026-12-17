<?php

declare(strict_types=1);

// Gate: nikic AST of the original == nikic AST of our PrettyPrinter output
// (positions, comments and Nop nodes ignored). The tree keeps one node per
// class constant and per property, and the type of each grouped use item,
// so both sides are normalised the same way: grouped constants and
// properties are split, and a group use's type moves to its items.
// Usage: php tools/quality/roundtrip.php [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

$strip = new class extends \PhpParser\NodeVisitorAbstract {
    /** @return int|list<\PhpParser\Node>|null */
    public function leaveNode(\PhpParser\Node $node): int|array|null
    {
        if ($node instanceof \PhpParser\Node\Stmt\Nop) {
            return \PhpParser\NodeVisitor::REMOVE_NODE;
        }

        if ($node instanceof \PhpParser\Node\Stmt\ClassConst && \count($node->consts) > 1) {
            return array_map(static fn(\PhpParser\Node\Const_ $const): \PhpParser\Node\Stmt\ClassConst => new \PhpParser\Node\Stmt\ClassConst([$const], $node->flags, [], $node->attrGroups, $node->type), $node->consts);
        }

        if ($node instanceof \PhpParser\Node\Stmt\Property && \count($node->props) > 1) {
            return array_map(static fn(\PhpParser\Node\PropertyItem $item): \PhpParser\Node\Stmt\Property => new \PhpParser\Node\Stmt\Property($node->flags, [$item], [], $node->type, $node->attrGroups, $node->hooks), $node->props);
        }

        if ($node instanceof \PhpParser\Node\Stmt\GroupUse && $node->type !== \PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN) {
            foreach ($node->uses as $use) {
                $use->type = $node->type;
            }

            $node->type = \PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN;
        }

        return null;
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
    $result = $kp->parse($src, new ParseConfig(bind: false, typeCheck: false));
    if ($result->hasErrors() || $result->ast === null) {
        $bad[] = "{$f} :: parser rejected oracle-accepted source";
        continue;
    }
    $printed = $pp->printFile($result->ast);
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
exit($n > 0 && $bad === [] ? 0 : 1);
