<?php

declare(strict_types=1);

// Measures how many references to PHP built-ins in a corpus are known to
// BuiltinRegistry (ADR-004). "Built-in" is decided by the running PHP
// (get_defined_functions()['internal'], internal constants, and
// ReflectionClass::isInternal()), so results depend on its extensions.
// Usage: php tools/quality/builtin-coverage.php [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;

$functions = array_flip(get_defined_functions()['internal']);
$constants = [];
foreach (get_defined_constants(true) as $extension => $values) {
    if ($extension !== 'user') {
        $constants += array_fill_keys(array_keys($values), true);
    }
}
unset($constants['true'], $constants['false'], $constants['null'], $constants['TRUE'], $constants['FALSE'], $constants['NULL']);
$isInternalClass = static function (string $name): bool {
    foreach (['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'] as $probe) {
        if ($probe($name, false)) {
            return (new ReflectionClass($name))->isInternal();
        }
    }

    return false;
};

$refs = ['function' => [], 'class' => [], 'constant' => []];
$finder = new \PhpParser\NodeFinder();
$files = corpus($argv[1] ?? null);

foreach ($files as $f) {
    try {
        $ast = nikic()->parse((string) file_get_contents($f)) ?? [];
    } catch (Throwable) {
        continue;
    }
    $ast = (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver()))->traverse($ast);

    foreach ($finder->find($ast, static fn(\PhpParser\Node $n): bool => true) as $n) {
        if ($n instanceof \PhpParser\Node\Expr\FuncCall && $n->name instanceof \PhpParser\Node\Name && !$n->name->isQualified()) {
            $name = strtolower($n->name->getLast());
            isset($functions[$name]) && ($refs['function'][$name] = ($refs['function'][$name] ?? 0) + 1);
        } elseif ($n instanceof \PhpParser\Node\Expr\ConstFetch && !$n->name->isQualified()) {
            $name = $n->name->getLast();
            isset($constants[$name]) && ($refs['constant'][$name] = ($refs['constant'][$name] ?? 0) + 1);
        } elseif (($n instanceof \PhpParser\Node\Expr\New_ || $n instanceof \PhpParser\Node\Expr\StaticCall || $n instanceof \PhpParser\Node\Expr\ClassConstFetch
                || $n instanceof \PhpParser\Node\Expr\StaticPropertyFetch || $n instanceof \PhpParser\Node\Expr\Instanceof_) && $n->class instanceof \PhpParser\Node\Name) {
            $name = $n->class->toString();
            $isInternalClass($name) && ($refs['class'][$name] = ($refs['class'][$name] ?? 0) + 1);
        } elseif ($n instanceof \PhpParser\Node\Stmt\Catch_) {
            foreach ($n->types as $type) {
                $name = $type->toString();
                $isInternalClass($name) && ($refs['class'][$name] = ($refs['class'][$name] ?? 0) + 1);
            }
        }
    }
}

$registry = new BuiltinRegistry();

printf("builtin-coverage: %d files, PHP %s (%d extensions loaded)\n", count($files), PHP_VERSION, count(get_loaded_extensions()));
foreach ($refs as $kind => $counts) {
    $total = array_sum($counts);
    $curated = array_sum(array_filter($counts, static fn(int $c, string $n): bool => $registry->has($n, includeRuntime: false), ARRAY_FILTER_USE_BOTH));
    $effective = array_sum(array_filter($counts, static fn(int $c, string $n): bool => $registry->has($n), ARRAY_FILTER_USE_BOTH));
    printf(
        "  %-8s references %5d (distinct %3d) | curated list %5.1f%% | curated + runtime reflection %5.1f%%\n",
        $kind,
        $total,
        count($counts),
        $total ? 100 * $curated / $total : 0,
        $total ? 100 * $effective / $total : 0,
    );
    $missing = array_filter($counts, static fn(int $c, string $n): bool => !$registry->has($n, includeRuntime: false), ARRAY_FILTER_USE_BOTH);
    arsort($missing);
    echo '           top outside the curated list: ' . implode(', ', array_map(static fn(string $n, int $c): string => "{$n}({$c})", array_keys(array_slice($missing, 0, 10, true)), array_slice($missing, 0, 10, true))) . "\n";
}
