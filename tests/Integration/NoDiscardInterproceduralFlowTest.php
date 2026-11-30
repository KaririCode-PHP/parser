<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NoDiscardRules;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\TestCase;

final class NoDiscardInterproceduralFlowTest extends TestCase
{
    public function testEveryPolymorphicTargetMustRequireResult(): void
    {
        $classes = 'class A { #[\NoDiscard] public function f(): int { return 1; } } class B extends A { #[\NoDiscard] public function f(): int { return 2; } } ';
        $body = 'function run(bool $flag) { if ($flag) { $x = new A(); } else { $x = new B(); } $x->f(); }';
        self::assertCount(1, self::warnings($classes . $body));
        $classes = str_replace('#[\NoDiscard] public function f(): int { return 2; }', 'public function f(): int { return 2; }', $classes);
        self::assertCount(0, self::warnings($classes . $body));
    }

    public function testUnknownReceiverAndConsumedResultsAreNotReported(): void
    {
        $source = 'class A { #[\NoDiscard] public function f(): int { return 1; } } ';
        self::assertCount(0, self::warnings($source . 'function run($x) { $x->f(); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); $v = $x->f(); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); $x->f(...); }'));
        self::assertCount(0, self::warnings($source . 'function run() { $x = new A(); unknown($x); $x->f(); }'));
    }

    public function testFlowPassDoesNotDuplicateLegacyWarnings(): void
    {
        $source = 'class A { #[\NoDiscard] public function f(): int { return 1; } } function run() { $x = new A(); $x->f(); }';
        self::assertCount(1, self::warnings($source, true));
    }

    public function testImportedAttributeAndFunctionIdentity(): void
    {
        $source = 'namespace A { use NoDiscard as Important; #[Important] function f(): int { return 1; } } namespace B { use function A\f as call; function run() { call(); } }';
        self::assertCount(1, self::warnings($source));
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
