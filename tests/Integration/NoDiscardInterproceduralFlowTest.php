<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NoDiscardRules;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoDiscardInterproceduralFlowTest extends TestCase
{
    #[Test]
    public function everyPolymorphicTargetMustRequireResult(): void
    {
        $classes = 'class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A { #[\NoDiscard] public function f(): int { return 2; } } ';
        $body = 'function run(bool $flag) { if ($flag) { $x = new A(); } else { $x = new B(); } $x->f(); }';
        self::assertCount(1, self::warnings($classes . $body));
        $classes = str_replace('#[\NoDiscard] public function f(): int { return 2; }', 'public function f(): int { return 2; }', $classes);
        self::assertCount(0, self::warnings($classes . $body));
    }

    #[Test]
    public function unknownReceiverAndConsumedResultsAreNotReported(): void
    {
        $source = 'class A { #[\NoDiscard] public function f(): int { return 1; } } ';
        self::assertCount(0, self::warnings($source . 'function run($x) { $x->f(); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); $v = $x->f(); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); $x->f(...); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); unknown($x); $x->f(); }'));
    }

    #[Test]
    public function flowPassDoesNotDuplicateLegacyWarnings(): void
    {
        $source = 'class A { #[\NoDiscard] public function f(): int { return 1; } } function run() { $x = new A(); $x->f(); }';
        self::assertCount(1, self::warnings($source, true));
    }

    #[Test]
    public function importedAttributeAndFunctionIdentity(): void
    {
        $source = 'namespace A { use NoDiscard as Important; #[Important] function f(): int { return 1; } } namespace B { use function A\f as call; function run() { call(); } }';
        self::assertCount(1, self::warnings($source));
    }

    #[Test]
    public function everyDiscardedCallOfABodyIsReportedWithItsTargets(): void
    {
        $source   = 'class A { #[\NoDiscard] public static function s(): int { return 1; } } #[\NoDiscard] function f(int $x = 0): int { return $x; } ';
        $messages = \array_map(static fn(Diagnostic $d): string => $d->message, self::warnings($source . 'function run() { f(1); A::s(); }'));

        self::assertEqualsCanonicalizing([
            'The return value of f() is expected to be consumed',
            'The return value of a::s() is expected to be consumed',
        ], $messages);
    }

    #[Test]
    public function aFirstClassCallableCallsNothing(): void
    {
        // f(...) and A::s(...) build closures: no result of f() or A::s() is dropped.
        $source = 'class A { #[\NoDiscard] public static function s(): int { return 1; } } #[\NoDiscard] function f(): int { return 1; } ';

        self::assertSame([], self::warnings($source . 'function run() { f(...); A::s(...); }'));
    }

    #[Test]
    public function aDiscardedClosureOrObjectIsNoCall(): void
    {
        $source = 'class A {} function run() { #[\NoDiscard] function (): int { return 1; }; #[\NoDiscard] fn(): int => 1; new A(); }';

        self::assertSame([], self::warnings($source));
    }

    #[Test]
    public function flowPassDoesNotDuplicateAnyLegacyWarning(): void
    {
        // The legacy pass reports both calls; the flow pass adds neither.
        $source = '#[\NoDiscard] function f(): int { return 1; } function run() { f(); f(); }';

        self::assertCount(2, self::warnings($source, true));
    }

    #[Test]
    public function aUnitPastTheCallGraphBudgetIsLeftAlone(): void
    {
        // More call sites than CallGraphBuilder takes: no graph, no warning.
        $source = '#[\NoDiscard] function f(): int { return 1; } function run() { ' . \str_repeat('f(); ', 1025) . '}';

        self::assertSame([], self::warnings($source));
    }

    /** @return list<Diagnostic> */
    private static function warnings(string $source, bool $legacy = false): array
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $bag = new DiagnosticBag();

        if ($legacy) {
            NoDiscardRules::check(ast: $parsed->ast, bag: $bag, budget: null);
        }

        NoDiscardRules::checkFlow($parsed->ast, $bag);

        return array_values(array_filter($bag->all(), static fn(Diagnostic $d): bool => $d->code === DiagnosticCode::DISCARDED_RETURN_VALUE));
    }
}
