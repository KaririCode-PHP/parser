<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoDiscardMethodTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function cases(): array
    {
        return [
            'static direct' => ['class C { #[\NoDiscard] public static function f(): int { return 1; } } C::f();', 1],
            'static forward' => ['C::f(); class C { #[\NoDiscard] public static function f(): int { return 1; } }', 1],
            'exact instance' => ['class C { #[\NoDiscard] public function f(): int { return 1; } } (new C())->f();', 1],
            'static inheritance' => ['class A { #[\NoDiscard] public static function f(): int { return 1; } } class B extends A {} B::f();', 1],
            'instance inheritance' => ['class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A {} (new B())->f();', 1],
            'override without annotation' => ['class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A { public function f(): int { return 2; } } (new B())->f(); (new A())->f();', 1],
            'abstract parent concrete method' => ['abstract class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A {} (new B())->f();', 1],
            'method and class aliases' => ['namespace Lib; use NoDiscard as Mark; class C { #[Mark] public static function f(): int { return 1; } } namespace App; use Lib\C as S; S::F(); \Lib\C::f();', 2],
            'parent alias' => ['namespace Lib; class A { #[\NoDiscard] public static function f(): int { return 1; } } namespace App; use Lib\A as Base; class B extends Base {} B::f();', 1],
            'trait ambiguity' => ['trait T { public function f(): int { return 2; } } class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A { use T; } (new B())->f();', 0],
            'private visibility' => ['class C { #[\NoDiscard] private static function f(): int { return 1; } } C::f();', 0],
            'protected visibility' => ['class C { #[\NoDiscard] protected function f(): int { return 1; } } (new C())->f();', 0],
            'dynamic dispatch' => ['class C { #[\NoDiscard] public function f(): int { return 1; } } $c = new C(); $c->f(); (new C())->$method();', 0],
            'static dynamic member' => ['class C { #[\NoDiscard] public static function f(): int { return 1; } } C::$method(); $class::f();', 0],
            'consumed result and callable' => ['class C { #[\NoDiscard] public static function f(): int { return 1; } #[\NoDiscard] public function g(): int { return 1; } } $v = C::f(); (void) C::f(); C::f(...); (new C())->g(...); $v = (new C())->g();', 0],
            'external parent unknown' => ['class C extends External {} C::f(); (new C())->f();', 0],
            'late static and this unresolved' => ['class C { #[\NoDiscard] public static function f(): int { return 1; } #[\NoDiscard] public function g(): int { return 1; } public function h(): void { static::f(); self::f(); $this->g(); } }', 0],
            'cycle is bounded' => ['class A extends B {} class B extends A {} A::f();', 0],
            'conditional class is not indexed' => ['if ($flag) { class C { #[\NoDiscard] public static function f(): int { return 1; } } } C::f();', 0],
        ];
    }

    #[DataProvider('cases')]
    public function testStaticallyKnownMethodResult(string $body, int $warnings): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $body);
        self::assertFalse($result->hasErrors(), $body);
        self::assertCount($warnings, array_filter(
            $result->diagnostics->all(),
            static fn(Diagnostic $diagnostic): bool => $diagnostic->code === DiagnosticCode::DISCARDED_RETURN_VALUE,
        ), $body);
    }
}
