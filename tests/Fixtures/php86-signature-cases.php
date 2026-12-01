<?php

declare(strict_types=1);

return [
    'unknown name' => ['function f($a) {} $g = f(unknown: ?);', true],
    'too many' => ['function f($a) {} $g = f(?, ?);', true],
    'too few' => ['function f($a, $b) {} $g = f(?);', true],
    'optional' => ['function f($a, $b = 2) {} $g = f(?);', false],
    'named reorder' => ['function f($a, $b) {} $g = f(b: ?, a: 1);', false],
    'case-sensitive parameter' => ['function f($a) {} $g = f(A: ?);', true],
    'named collision' => ['function f($a, $b) {} $g = f(?, a: 1);', true],
    'rest' => ['function f($a, $b) {} $g = f(?, ...);', false],
    'variadic' => ['function f(...$a) {} $g = f(?, ?, ?);', false],
    'reference placeholder' => ['function f(&$a) {} $g = f(?);', false],
    'namespace alias' => ['namespace A { function f($a) {} } namespace B { use function A\f as g; $p = g(?, ?); }', true],
    'required after default' => ['function f($a = 1, $b) {} $g = f(b: ?);', true],
];
