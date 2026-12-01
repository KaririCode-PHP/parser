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
    'rest trailing comma' => ['f(1, ...,);', true],
    'first class callable trailing comma' => ['f(...,);', true],
    'grouped nullsafe receiver' => ['($obj?->child)->f(?);', false],
    'grouped callable value' => ['($obj?->f)(?);', true],
    'rest followed by argument' => ['f(1, ..., ?);', false],
    'named rest' => ['f(a: ...);', false],
    'legacy ternary' => ['$x = $a ? $b : $c;', true],
    'legacy callable' => ['$f = strlen(...);', true],
    'readonly default' => ['class C { public readonly int $x = 1; }', true],
];
