<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Semantic\Inheritance\CompileTimeLinker;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\SemanticContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What CompileTimeLinker decides that no other test pinned: a type-check
 * error elsewhere does not stop linking; PHP 8.4's `#[\Override]` on a
 * property stops the class; a method error wins over an unresolved
 * property, an unresolved property keeps the class for run time, and a
 * parent's private property does not; which errors count as inside a
 * class; an error reading a class is the only one reported for it; the
 * budget checked at each statement, and the classes read released when it
 * stops the link; the order of the class-likes it is given. Where the
 * full parser is used, each expected list matches `php -l` of PHP 8.4.28.
 * The full gate left these CompileTimeLinker.php mutants escaped
 * (docs/quality/mutation-escaped-record-wave-1.md).
 */
final class MutationLinkerEdgesTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function compileTimeErrors(): iterable
    {
        yield 'a type-check error elsewhere does not stop linking' => [
            '<?php class C { public readonly int $x { get => 1; } } class A { public function f(int $x) {} } class B extends A { public function f(string $x) {} }',
            ['Hooked properties cannot be readonly @16-52', 'Declaration of B::f(string $x) must be compatible with A::f(int $x) @116-147'],
        ];
        yield '#[\Override] on a property stops the class' => [
            '<?php class B { #[\Override] public int $p; #[\Override] public function m(): void {} }',
            ['Attribute "Override" cannot target property (allowed targets: method) @29-42'],
        ];
        yield 'a method error wins over an unresolved property' => [
            '<?php class A { public function f(int $x) {} public X $p; } class B extends A { public function f(string $x) {} public Y $p; }',
            ['Declaration of B::f(string $x) must be compatible with A::f(int $x) @80-111'],
        ];
        yield 'a parent\'s private property does not keep the class for run time' => [
            '<?php class A { private X $p; } class B extends A { public Y $p; } class C extends B { public function f(string $a) {} } class D extends C { public function f(int $a) {} }',
            ['Declaration of D::f(int $a) must be compatible with C::f(string $a) @141-169'],
        ];
        yield 'an unresolved second property keeps the class for run time' => [
            '<?php class A { public int $p; public Y $q; public const C = 1; } class B extends A { public int $p; public Z $q; protected const C = 2; }',
            [],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('compileTimeErrors')]
    #[Test]
    public function php84ReportsWhatZendReportsAtCompileTime(string $source, array $expected): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));

        self::assertSame($expected, self::messages($result->diagnostics));
    }

    #[Test]
    public function anErrorReadingAClassIsTheOnlyOneReportedForIt(): void
    {
        // Without the type checker's walk the linker is first to see the error.
        // Zend would stop at the property's attribute; the linker stops at the
        // first member it cannot read and checks nothing more of the class.
        $ast = (new PhpParser())->parse(
            '<?php class B { #[\Override] public int $p; public function __toString(int $bad): string { return ""; } }',
            new ParseConfig(bind: false, typeCheck: false),
        )->ast;
        self::assertNotNull($ast);
        $bag = new DiagnosticBag();

        self::linker($bag)->link(ast: $ast, classLikes: self::classLikes($ast->children()));

        self::assertSame(['Method B::__toString() cannot take arguments @44-103'], self::messages($bag));
    }

    #[Test]
    public function anErrorStartingAtTheFirstByteOfAClassStopsIt(): void
    {
        [$ast, $classes] = self::tree();
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::INCOMPATIBLE_INHERITANCE, pass: PassKind::TypeCheck, message: 'earlier', span: $classes[1]->span());

        self::linker($bag)->link(ast: $ast, classLikes: $classes);

        self::assertSame(['earlier @' . $classes[1]->span()->start->offset . '-' . $classes[1]->span()->end->offset], self::messages($bag));
    }

    #[Test]
    public function anErrorStartingRightAfterAClassLeavesItLinked(): void
    {
        [$ast, $classes] = self::tree();
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::INCOMPATIBLE_INHERITANCE, pass: PassKind::TypeCheck, message: 'next', span: $classes[2]->span());

        self::linker($bag)->link(ast: $ast, classLikes: $classes);

        self::assertSame(
            ['next @' . $classes[2]->span()->start->offset . '-' . $classes[2]->span()->end->offset, 'Declaration of B::f(string $x) must be compatible with A::f(int $x) @67-98'],
            self::messages($bag),
        );
    }

    #[Test]
    public function classesNestedInOneStatementAreLinkedInSourceOrderWhateverTheOrderGiven(): void
    {
        $ast = (new PhpParser())->parse(
            '<?php function f() { class A { #[\Override] public function m(): void {} } class B { #[\Override] public function n(): void {} } }',
            new ParseConfig(bind: false, typeCheck: false),
        )->ast;
        self::assertNotNull($ast);
        [$a, $b] = self::nestedClasses($ast);
        $bag     = new DiagnosticBag();

        self::linker($bag)->link(ast: $ast, classLikes: [$b, $a]);

        self::assertSame([
            'A::m() has #[\Override] attribute, but no matching parent method exists @44-72',
            'B::n() has #[\Override] attribute, but no matching parent method exists @98-126',
        ], self::messages($bag));
    }

    #[Test]
    public function anAbortedLinkLeavesNoCyclesForTheCollector(): void
    {
        // The tree outlives the links, so only what a link leaves behind is collected.
        [$ast, $classes] = self::tree();
        \gc_collect_cycles();

        for ($i = 0; $i < 3; ++$i) {
            $bag    = new DiagnosticBag();
            $calls  = 0;
            $budget = new ResourceBudget(limits: new ResourceLimits(cancellationProbe: static function () use (&$calls): bool {
                return ++$calls === 2;
            }), bag: $bag);

            try {
                self::linker($bag, $budget)->link(ast: $ast, classLikes: $classes);
                self::fail('the budget must stop the linker at the second statement');
            } catch (ResourceExhausted) {
            }

            // A was read before B's statement stopped the link.
            self::assertSame(2, $calls);
        }

        self::assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function theBudgetIsCheckedAtEachStatement(): void
    {
        [$ast, $classes] = self::tree();
        $bag    = new DiagnosticBag();
        $budget = new ResourceBudget(limits: new ResourceLimits(cancellationProbe: static fn(): bool => true), bag: $bag);

        try {
            self::linker($bag, $budget)->link(ast: $ast, classLikes: $classes);
            self::fail('a cancelled budget must stop the linker');
        } catch (ResourceExhausted) {
        }

        self::assertSame(['Resource limit exceeded: cancelled @6-46'], self::messages($bag));
    }

    /** @return array{Node, list<ClassNode>} A, then B extending it with an incompatible method, then C touching B */
    private static function tree(): array
    {
        $ast = (new PhpParser())->parse(
            '<?php class A { public function f(int $x) {} } class B extends A { public function f(string $x) {} }class C {}',
            new ParseConfig(bind: false, typeCheck: false),
        )->ast;
        self::assertNotNull($ast);

        return [$ast, self::classLikes($ast->children())];
    }

    /** @return list<ClassNode> the classes nested anywhere under $node, in source order */
    private static function nestedClasses(Node $node): array
    {
        $found = [];

        foreach ($node->children() as $child) {
            if ($child instanceof ClassNode) {
                $found[] = $child;
            }

            \array_push($found, ...self::nestedClasses($child));
        }

        return $found;
    }

    /**
     * @param list<Node> $nodes
     * @return list<ClassNode>
     */
    private static function classLikes(array $nodes): array
    {
        return array_map(static function (Node $node): ClassNode {
            self::assertInstanceOf(ClassNode::class, $node);

            return $node;
        }, $nodes);
    }

    private static function linker(DiagnosticBag $bag, ?ResourceBudget $budget = null): CompileTimeLinker
    {
        return new CompileTimeLinker(
            internals: new InternalClasses(PhpVersion::Php84),
            bag: $bag,
            context: new SemanticContext(targetVersion: PhpVersion::Php84, budget: $budget),
        );
    }

    /** @return list<string> */
    private static function messages(DiagnosticBag $bag): array
    {
        return array_map(static fn($d): string => "{$d->message} @{$d->span->start->offset}-{$d->span->end->offset}", $bag->all());
    }
}
