<?php

declare(strict_types=1);

// PHP 8.6 parameter doc comments (ADR-015). Each source declares one
// parameter list; the target names it for Reflection: a function, a
// [class, method] pair, 'hook' for the set hook of C::$x, or 'closure' for
// the closure in $fn. Then the doc comment of each parameter as
// ReflectionParameter::getDocComment() gives it under Zend 8.6.0, false
// for none. A fourth entry is what Node::docComment() gives where the
// parser documents a divergence from Zend.
//
// tools/quality/php86-parameter-doc-oracle.php checks the third entries
// against Zend 8.6 and every entry against the parser.

return [
    'before and after' => ['function f(/** a */ $x /** b */, /** c */ $y, $z /** d */) {}', 'f', ['/** b */', '/** c */', '/** d */']],
    'the last of several' => ['function f(/** a */ /** b */ $x, $u /** i */ /** j */) {}', 'f', ['/** b */', '/** j */']],
    'after the default value' => ['function f(/* plain */ $v /** g */ = 1 /** h */) {}', 'f', ['/** h */']],
    'before the equals sign' => ['function f($x /** g */ = 1) {}', 'f', ['/** g */']],
    'before the default value' => ['function f($x = /** d */ 1) {}', 'f', ['/** d */']],
    'inside the type' => ['function f(int /** t */ $x, A|/** u */B $y) {}', 'f', ['/** t */', '/** u */']],
    'between the modifiers' => ['class C { function __construct(public /** m */ readonly int $x) {} }', ['C', '__construct'], ['/** m */']],
    'around the attribute groups' => ['function f(/** e */ #[A] /** f */ $w) {}', 'f', ['/** f */']],
    'between attribute groups' => ['function f(#[A] /** x */ #[B] $p) {}', 'f', ['/** x */']],
    'touching an attribute group' => ['function f(#[A]/** x */$p) {}', 'f', ['/** x */']],
    'inside attribute arguments' => ['function f(#[A(/** inner */ 1)] $x) {}', 'f', [false]],
    'not carried to the next parameter' => ['function f($x /** b */, $y) {}', 'f', ['/** b */', false]],
    'only before the first parameter' => ['function f(/** a */ $x, $y) {}', 'f', ['/** a */', false]],
    'after a trailing comma' => ['function f($x, /** c */) {}', 'f', [false]],
    'variadic' => ['function f(...$rest /** r */) {}', 'f', ['/** r */']],
    'by reference' => ['function f(& /** r */ $ref, &$s /** s */) {}', 'f', ['/** r */', '/** s */']],
    'plain comments' => ["function f(/* plain */ \$x, \$y // line\n) {}", 'f', [false, false]],
    'a doc comment, then a plain one' => ['function f(/** a */ /* plain */ $x) {}', 'f', ['/** a */']],
    'a line comment after a doc comment' => ["function f(\$x /** b */ // line\n) {}", 'f', ['/** b */']],
    'the doc comment of the function' => ['/** fn */ function f($x) {}', 'f', [false]],
    'method' => ['class C { function m(/** a */ $x /** b */) {} }', ['C', 'm'], ['/** b */']],
    'interface method' => ['interface I { function m($x /** b */); }', ['I', 'm'], ['/** b */']],
    'closure' => ['$fn = static function (/** a */ $p) {};', 'closure', ['/** a */']],
    'arrow function' => ['$fn = fn(/** a */ $x /** b */) => 1;', 'closure', ['/** b */']],
    'promoted' => ['class C { function __construct(/** a */ public int $x /** b */, private $y) {} }', ['C', '__construct'], ['/** b */', false]],
    'promoted with hooks' => ['class C { function __construct(/** a */ public int $x { get => 1; }) {} }', ['C', '__construct'], ['/** a */']],
    'before a hook list' => ['class C { function __construct(public int $x /** t */ { get => 1; }) {} }', ['C', '__construct'], ['/** t */']],
    'after a hook list' => ['class C { function __construct(public int $x { get => 1; } /** u */) {} }', ['C', '__construct'], [false]],
    'hook parameter' => ['class C { public int $x { set(/** v */ int $value) { } } }', 'hook', ['/** v */']],
    'inside a closure in the default value' => ['function f($x = static function () { /** d */ }) {}', 'f', [false]],

    // Divergences: PHP binds the doc comment it lexed last before the end
    // of the parameter, unless a later declaration took it first; the
    // parser keeps a parameter's comments to the ones between its parts.
    'between the function name and its parameters' => ['function f /** x */ ($p) {}', 'f', ['/** x */'], [false]],
    'inside the default value' => ['function f($x = [/** d */ 1]) {}', 'f', ['/** d */'], [false]],
    'before a closure as the default value' => ['function f(/** a */ $x = static function () {}) {}', 'f', [false], ['/** a */']],
];
