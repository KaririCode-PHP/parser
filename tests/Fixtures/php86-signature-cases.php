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
    'reference literal' => ['function f(&$a, $b) {} $g = f(1, ?);', true],
    'reference variable' => ['function f(&$a, $b) {} $a = 1; $g = f($a, ?);', false],
    'reference expression' => ['function f(&$a, $b) {} $a = 1; $g = f($a + 1, ?);', true],
    'named reference literal' => ['function f(&$a, $b) {} $g = f(a: 1, b: ?);', true],
    'rest reference' => ['function f($a, &$b) {} $g = f(1, ...);', false],
    'unknown variadic placeholder' => ['function f(...$a) {} $g = f(unknown: ?);', true],
    'named variadic placeholder' => ['function f(...$a) {} $g = f(?, a: ?);', true],
    'named rest coverage' => ['function f($a, $b, $c) {} $g = f(b: ?, ...);', false],
    'rest empty' => ['function f($a) {} $g = f(?, ...);', false],
    'static missing' => ['class C { public static function f($a, $b) {} } $g = C::f(?);', true],
    'static wrong name' => ['class C { public static function f($a) {} } $g = C::f(b: ?);', true],
    'static valid' => ['class C { public static function f($a) {} } $g = C::f(?);', false],
    'inherited static' => ['class P { public static function f($a) {} } class C extends P {} $g = C::f(?, ?);', true],
    'magic static' => ['class C { public static function __callStatic($name, $args) {} } $g = C::f(?, ?);', false],
    'fresh instance missing' => ['class C { public function f($a, $b) {} } $g = (new C)->f(?);', true],
    'fresh instance valid' => ['class C { public function f($a) {} } $g = (new C)->f(?);', false],
];
