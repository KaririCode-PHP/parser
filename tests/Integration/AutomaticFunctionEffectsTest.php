<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AbstractType;
use KaririCode\Parser\Semantic\AutomaticFunctionEffects;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\DataFlowSolver;
use KaririCode\Parser\Semantic\HeapFlowState;
use KaririCode\Parser\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\TestCase;

final class AutomaticFunctionEffectsTest extends TestCase
{
    public function testScalarReturnAndLocalAssignmentAreInferred(): void
    {
        $summary = AutomaticFunctionEffects::infer(self::function('function flag(): bool { $x = true; return $x; }'));
        self::assertNotNull($summary);
        self::assertFalse($summary->mayThrow);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::True_)));
        $state = self::analyse('function flag(): bool { $x = true; return $x; }', '$y = \flag();');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    public function testProjectionPreservesArrayCopyAndKeyFacts(): void
    {
        $source = 'function identity($x) { $copy = $x; return $copy; }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertSame(0, $summary->returnArgument);
        $state = self::analyse($source, '$k = 0; $key = \identity($k); $a = [true]; $b = \identity($a); $b[0] = false; $x = $a[$key];');
        self::assertFalse($state->isInvalidated());
        self::assertSame([0], $state->types->keyCandidates('$key'));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    public function testReferenceReplacementAndVoidReturn(): void
    {
        $source = 'function resetValue(&$x): void { $x = false; }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertTrue($summary->parameters[0]->replacement?->equivalent(AbstractType::of(Kind::False_)));
        $state = self::analyse($source, '$x = 1; $y = true; \resetValue($x);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue(self::analyse($source, '\resetValue(1);')->isInvalidated());
    }

    public function testReferenceWriteMustBeUnconditionalAndNonprojected(): void
    {
        foreach (['function f(&$x) {}', 'function f(&$x, $y) { $x = $y; }', 'function f(&$x) { if ($x) { $x = 1; } }'] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }
    }

    public function testTypedArgumentAndReturnCoercionRemainConservative(): void
    {
        $source = 'function id(int|string $x): int|string { return $x; }';
        self::assertFalse(self::analyse($source, '$x = \id(1);')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = \id(true);')->isInvalidated());
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f(): float { return 1; }')));
        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(?int $x): ?int { return $x; }')));
    }

    public function testUnsupportedBodiesDoNotProducePartialSummaries(): void
    {
        foreach ([
            'function f() { return unknown(); }',
            'function f() { return f(); }',
            'function f() { global $x; $x = 1; }',
            'function f() { $GLOBALS["x"] = 1; }',
            'function f() { return $unknown; }',
            'function f($x) { $x->p = 1; }',
            'function f() { throw new Exception(); }',
            'function &f($x) { return $x; }',
            'function f($x = 1) { return $x; }',
            'function f(...$x) { return $x; }',
        ] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }
    }

    public function testIndexRequiresExplicitGlobalIdentityAndRejectsDuplicates(): void
    {
        $source = 'function f() { return 1; }';
        self::assertFalse(self::analyse($source, '$x = \F();')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = f();')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = \missing();')->isInvalidated());
        self::assertNull(InferredFunctionIndex::fromGlobalBlock(self::block('function f() {} function F() {}')));
        self::assertNull(InferredFunctionIndex::fromGlobalBlock(self::block('if ($flag) { function f() {} }')));
    }

    public function testImplicitReturnAndUnreachableTail(): void
    {
        $summary = AutomaticFunctionEffects::infer(self::function('function f() { $x = 1; }'));
        self::assertNotNull($summary);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::Null_)));
        $summary = AutomaticFunctionEffects::infer(self::function('function f() { return true; unknown(); }'));
        self::assertNotNull($summary);
        self::assertFalse($summary->mayThrow);
    }

    public function testMissingDeclaredReturnIsNotCertifiedAsNonThrowing(): void
    {
        foreach (['function f(): ?int {}', 'function f(): mixed {}', 'function f(): null {}'] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }

        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(): ?int { return null; }')));
        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(): void { return; }')));
    }

    public function testUnreachableYieldPreventsOrdinaryFunctionSummary(): void
    {
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f() { return true; yield 1; }')));
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f() { return true; yield from []; }')));
    }

    private static function function(string $source): FunctionNode
    {
        $node = self::block($source)->statements()[0];
        self::assertInstanceOf(FunctionNode::class, $node);

        return $node;
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }

    private static function analyse(string $declarations, string $source): HeapFlowState
    {
        $index = InferredFunctionIndex::fromGlobalBlock(self::block($declarations));
        self::assertNotNull($index);
        $graph = ControlFlowBuilder::build(self::block($source));
        self::assertNotNull($graph);
        $domain = new PhpHeapTransfer('inferred', new HeapTransferPolicy(inferredFunctions: $index));
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
