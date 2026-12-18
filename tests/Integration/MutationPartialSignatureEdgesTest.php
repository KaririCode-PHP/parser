<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PartialSignatureRules;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PartialMethodSignatures: which methods a PHP 8.6 partial application
 * resolves, how its warning names them (as Zend does, as declared), the
 * limits of the parent search, and the budget's polls (one per class
 * searched, one per member indexed).
 */
final class MutationPartialSignatureEdgesTest extends TestCase
{
    #[Test]
    public function targetsAreNamedAsDeclared(): void
    {
        self::assertSame(['Partial application of Foo(): too many arguments or placeholders'], self::warnings('function Foo($a) {} $g = foo(?, ?);'));
        self::assertSame(['Partial application of A\F(): too many arguments or placeholders'], self::warnings('namespace A { function F($a) {} } namespace B { use function A\f as g; $p = g(?, ?); }'));
        self::assertSame(['Partial application of App\Models\Post::Make(): missing required parameter'], self::warnings('namespace App\Models; class Post { public static function Make($a, $b) {} } $g = Post::make(?);'));
        // The class that declares the method.
        self::assertSame(['Partial application of P::F(): too many arguments or placeholders'], self::warnings('class P { public static function F($a) {} } class C extends P {} $g = C::f(?, ?);'));
    }

    #[Test]
    public function onlyPublicConcreteMethodsOfTheCallsKindAreResolved(): void
    {
        foreach ([
            'class C { private static function f($a, $b) {} } $g = C::f(?);',
            'class C { protected static function f($a, $b) {} } $g = C::f(?);',
            'abstract class C { abstract public static function f($a, $b); } $g = C::f(?);',
            'class C { public function f($a, $b) {} } $g = C::f(?);',
            'class C { public static function f($a, $b) {} } $g = (new C)->f(?);',
            // Declared twice (a compile error): no method is resolved.
            'class C { public static function f($a, $b) {} public static function F() {} } $g = C::f(?);',
        ] as $body) {
            self::assertSame([], self::warnings($body), $body);
        }
    }

    #[Test]
    public function theParentChainIsFollowedFor256Classes(): void
    {
        $chain = static function (int $classes): string {
            $source = 'class C1 { public static function f($a, $b) {} } ';

            for ($i = 2; $i <= $classes; ++$i) {
                $source .= 'class C' . $i . ' extends C' . ($i - 1) . ' {} ';
            }

            return $source . '$g = C' . $classes . '::f(?);';
        };

        self::assertCount(1, self::warnings($chain(256)));
        self::assertSame([], self::warnings($chain(257)));
    }

    #[Test]
    public function aCyclicHierarchyEndsTheSearch(): void
    {
        // Zend stops declaring A, whose parent is unknown then; the search ends at the first class seen again.
        $polls  = 0;
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse(
            '<?php class A extends B {} class B extends A {} $g = A::f(?);',
            new ParseConfig(targetVersion: PhpVersion::Php86, limits: new ResourceLimits(cancellationProbe: static function () use (&$polls): bool {
                return ++$polls > 100_000;
            })),
        );

        self::assertSame([], $result->diagnostics->all());
    }

    #[Test]
    public function aDynamicMethodNameIsNotLookedUp(): void
    {
        // Class C is searched only if the name is: D is no class, so its search polls nothing.
        self::assertSame(self::polls('class D {} $g = C::{$x}(?);'), self::polls('class C {} $g = C::{$x}(?);'));
        self::assertSame(self::polls('class D {} $g = C::$x(?);'), self::polls('class C {} $g = C::$x(?);'));
    }

    #[Test]
    public function eachClassSearchedCostsOnePoll(): void
    {
        // A private method ends the search unresolved, so no signature is read.
        $classes = 'class P { private static function f($a) {} } class C extends P {} ';

        self::assertSame(2, self::polls($classes . '$g = C::f(?);') - self::polls($classes . '$g = D::f(?);'));
    }

    #[Test]
    public function eachMemberIndexedCostsOnePoll(): void
    {
        $members = '{ public function a() {} public function b() {} public $c; }';

        self::assertSame(3, self::polls('class C ' . $members) - self::polls('trait C ' . $members));
    }

    /** @return list<string> */
    private static function warnings(string $body): array
    {
        $result   = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86));
        $warnings = [];

        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::TYPE_MISMATCH && \str_starts_with($diagnostic->message, 'Partial application of ')) {
                $warnings[] = $diagnostic->message;
            }
        }

        return $warnings;
    }

    /** The polls of PartialSignatureRules alone. */
    private static function polls(string $body): int
    {
        $ast = (new PhpParser())->parse('<?php ' . $body, new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php86))->ast;
        self::assertInstanceOf(Node::class, $ast);
        $polls  = 0;
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$polls): bool {
            ++$polls;

            return false;
        }), new DiagnosticBag());

        PartialSignatureRules::check($ast, new DiagnosticBag(), $budget);

        return $polls;
    }
}
