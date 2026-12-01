<?php

declare(strict_types=1);

return [
    'positional partial' => ['f(1, ?);', true],
    'named partial' => ['f(b: ?, a: 1);', true],
    'remaining partial' => ['f(1, ...);', true],
    'constant partial' => ['const F = str_replace(" ", "", ?);', true],
    'variable constant argument' => ['const F = f($x, ?);', false],
    'constructor' => ['new C(1, ?);', false],
    'unpacking' => ['f(?, ...$args);', false],
    'nonfinal rest' => ['f(..., ?);', false],
    'positional after named' => ['f(a: 1, ?);', false],
    'direct nullsafe' => ['$obj?->f(1, ?);', false],
    'nullsafe receiver chain' => ['$obj?->child->f(?);', false],
    'nullsafe method chain' => ['$obj?->child()->f(?);', false],
    'separate nullsafe argument' => ['f($obj?->value, ?);', true],
    'missing constant override' => ['class C { #[\Override] const X = 1; }', false],
    'missing enum override' => ['enum E { #[\Override] case A; }', false],
    'legacy ternary' => ['$x = $a ? $b : $c;', true],
    'legacy callable' => ['$f = strlen(...);', true],
    'readonly default' => ['class C { public readonly int $x = 1; }', true],
];
