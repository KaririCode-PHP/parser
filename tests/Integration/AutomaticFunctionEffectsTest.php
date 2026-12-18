<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\AutomaticFunctionEffects;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\InferredFunctionIndex;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AutomaticFunctionEffectsTest extends TestCase
{
    #[Test]
    public function scalarReturnAndLocalAssignmentAreInferred(): void
    {
        $summary = AutomaticFunctionEffects::infer(self::function('function flag(): bool { $x = true; return $x; }'));
        self::assertNotNull($summary);
        self::assertFalse($summary->mayThrow);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::True_)));
        $state = self::analyse('function flag(): bool { $x = true; return $x; }', '$y = \flag();');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function projectionPreservesArrayCopyAndKeyFacts(): void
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

    #[Test]
    public function referenceReplacementAndVoidReturn(): void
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

    #[Test]
    public function referenceWriteMustBeUnconditionalAndNonprojected(): void
    {
        foreach (['function f(&$x) {}', 'function f(&$x, $y) { $x = $y; }', 'function f(&$x) { if (unknown()) { $x = 1; } }'] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }
    }

    #[Test]
    public function typedArgumentAndReturnCoercionRemainConservative(): void
    {
        $source = 'function id(int|string $x): int|string { return $x; }';
        self::assertFalse(self::analyse($source, '$x = \id(1);')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = \id(true);')->isInvalidated());
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f(): float { return 1; }')));
        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(?int $x): ?int { return $x; }')));
    }

    #[Test]
    public function unsupportedBodiesDoNotProducePartialSummaries(): void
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

    #[Test]
    public function indexRequiresExplicitGlobalIdentityAndRejectsDuplicates(): void
    {
        $source = 'function f() { return 1; }';
        self::assertFalse(self::analyse($source, '$x = \F();')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = f();')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = \missing();')->isInvalidated());
        self::assertNull(InferredFunctionIndex::fromGlobalBlock(self::block('function f() {} function F() {}')));
        self::assertNull(InferredFunctionIndex::fromGlobalBlock(self::block('if ($flag) { function f() {} }')));
    }

    #[Test]
    public function implicitReturnAndUnreachableTail(): void
    {
        $summary = AutomaticFunctionEffects::infer(self::function('function f() { $x = 1; }'));
        self::assertNotNull($summary);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::Null_)));
        $summary = AutomaticFunctionEffects::infer(self::function('function f() { return true; unknown(); }'));
        self::assertNotNull($summary);
        self::assertFalse($summary->mayThrow);
    }

    #[Test]
    public function missingDeclaredReturnIsNotCertifiedAsNonThrowing(): void
    {
        foreach (['function f(): ?int {}', 'function f(): mixed {}', 'function f(): null {}'] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }

        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(): ?int { return null; }')));
        self::assertNotNull(AutomaticFunctionEffects::infer(self::function('function f(): void { return; }')));
    }

    #[Test]
    public function unreachableYieldPreventsOrdinaryFunctionSummary(): void
    {
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f() { return true; yield 1; }')));
        self::assertNull(AutomaticFunctionEffects::infer(self::function('function f() { return true; yield from []; }')));
    }

    #[Test]
    public function transitiveProjectionIsIndependentOfDeclarationOrder(): void
    {
        $source = 'function outer($x) { return \middle($x); } function middle($x) { $y = \leaf($x); return $y; } function leaf($x) { return $x; }';
        $state = self::analyse($source, '$key = 0; $k = \outer($key); $a = [true]; $v = $a[$k];');
        self::assertFalse($state->isInvalidated());
        self::assertSame([0], $state->types->keyCandidates('$k'));
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function transitiveReferenceWriteReachesOuterCaller(): void
    {
        $source = 'function outer(&$x) { \middle($x); } function middle(&$x) { \leaf($x); } function leaf(&$x) { $x = false; }';
        $state = self::analyse($source, '$x = 1; $y = true; \outer($x);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function referenceWriteToByValueLocalDoesNotEscape(): void
    {
        $source = 'function outer(int $x): bool { \leaf($x); return $x; } function leaf(&$x) { $x = false; }';
        $state = self::analyse($source, '$x = 1; $y = \outer($x);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function cyclicAndUnknownDependenciesDoNotPoisonIndependentFunctions(): void
    {
        $source = 'function a() { return \b(); } function b() { return \a(); } function selfCycle() { return \selfCycle(); } function unknownLeaf() { return \missing(); } function wrapper() { return \unknownLeaf(); } function good() { return true; }';
        foreach (['a', 'b', 'selfCycle', 'wrapper'] as $name) {
            self::assertTrue(self::analyse($source, '$x = \\' . $name . '();')->isInvalidated());
        }
        self::assertFalse(self::analyse($source, '$x = \good();')->isInvalidated());
    }

    #[Test]
    public function transitiveSignatureAndAliasChecksRejectUnsupportedCalls(): void
    {
        foreach ([
            'function outer() { return \leaf(true); } function leaf(int $x) { return $x; }',
            'function outer(int $x) { \leaf($x, $x); } function leaf(&$x, &$y) { $x = 1; $y = false; }',
            'function outer() { return leaf(); } function leaf() { return true; }',
            'function outer() { return \leaf(\leaf(1)); } function leaf($x) { return $x; }',
            'function outer() { \leaf(1); } function leaf(&$x) { $x = false; }',
        ] as $source) {
            $call = str_contains($source, 'outer(int') ? '\outer(1);' : '\outer();';
            self::assertTrue(self::analyse($source, $call)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function propagationBudgetDoesNotCertifyDeeperDependencies(): void
    {
        $source = 'function f0() { return true; }';

        for ($i = 1; $i <= 16; ++$i) {
            $source .= ' function f' . $i . '() { return \f' . ($i - 1) . '(); }';
        }

        self::assertFalse(self::analyse($source, '$x = \f15();')->isInvalidated());
        self::assertTrue(self::analyse($source, '$x = \f16();')->isInvalidated());
    }

    #[Test]
    public function conditionalReturnsJoinAllReachableValues(): void
    {
        $source = 'function f(bool $flag): bool { if ($flag) { return true; } else { return false; } }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        self::assertFalse($summary->mayThrow);
        $state = self::analyse($source, '$x = \f(true);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function conditionalAssignmentsAndEarlyReturnPreserveProjection(): void
    {
        $source = 'function f(bool $flag, $value) { if ($flag) { return $value; } else { $copy = $value; } return $copy; }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertSame(1, $summary->returnArgument);
        $state = self::analyse($source, '$key = 0; $k = \f(true, $key); $a = [true]; $x = $a[$k];');
        self::assertFalse($state->isInvalidated());
        self::assertSame([0], $state->types->keyCandidates('$k'));
    }

    #[Test]
    public function conditionalReferenceWritesJoinAndPreserveUnchangedPath(): void
    {
        $source = 'function f(bool $flag, int &$x): void { if ($flag) { $x = false; } }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertTrue($summary->parameters[1]->replacement?->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        $state = self::analyse($source, '$x = 1; \f(true, $x);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function elseIfAndTransitiveEffectsAreComposed(): void
    {
        $source = 'function f(bool $a, bool $b): int|bool { if ($a) { return \leaf(); } elseif ($b) { return false; } return 1; } function leaf(): bool { return true; }';
        $state = self::analyse($source, '$x = \f(true, false);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(...[Kind::Integer, Kind::True_, Kind::False_])));
    }

    #[Test]
    public function provedDeadBranchDoesNotContributeUnknownEffects(): void
    {
        $source = 'function f(): bool { if (false) { unknown(); } return true; }';
        $summary = AutomaticFunctionEffects::infer(self::function($source));
        self::assertNotNull($summary);
        self::assertTrue($summary->returnType->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function rejectsUninitializedLocalsMissingReturnsAndUnprovedPaths(): void
    {
        foreach ([
            'function f(bool $flag) { if ($flag) { $x = 1; } return $x; }',
            'function f(bool $flag): ?int { if ($flag) { return 1; } }',
            'function f(bool $flag) { if ($flag) { unknown(); } return true; }',
            'function f(bool $flag) { while ($flag) { $flag = false; } return true; }',
            'function f(bool $flag, $a, $b) { if ($flag) { return $a; } return $b; }',
            'function f() { if ($unknown) { return true; } return false; }',
        ] as $source) {
            self::assertNull(AutomaticFunctionEffects::infer(self::function($source)), $source);
        }
    }

    #[Test]
    public function pathBudgetRejectsExponentialBranching(): void
    {
        $source = 'function f(bool $flag) { ' . str_repeat('if ($flag) { $x = 1; } else { $x = 2; } ', 10) . 'return $x; }';
        self::assertNull(AutomaticFunctionEffects::infer(self::function($source)));
    }

    #[Test]
    public function specializationUsesActualBooleanArgumentsWithoutCrossCallContamination(): void
    {
        $source = 'function f(bool $flag): int|bool { if ($flag) { return 1; } return false; }';
        $state = self::analyse(declarations: $source, source: '$a = \f(true); $b = \f(false);', specialize: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function specializedNativePredicatesAndTransitiveArguments(): void
    {
        $source = 'function outer(int|string $x): int|bool { return \leaf($x); } function leaf(int|string $x): int|bool { if (\is_int($x)) { return $x; } return false; }';
        $state = self::analyse(declarations: $source, source: '$a = \outer(1); $b = \outer("x");', specialize: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function specializationRefinesUnionAndJoinsReturns(): void
    {
        $source = 'function f(int|string|null $x): int|bool { if ($x !== null && \is_int($x)) { return $x; } return false; }';
        $state = self::analyse(declarations: $source, source: 'if ($flag) { $x = 1; } else { $x = null; } $y = \f($x);', specialize: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function specializationDoesNotCertifyUnknownReachableEffects(): void
    {
        $source = 'function f(bool $flag): bool { if ($flag) { unknown(); } return false; }';
        self::assertFalse(self::analyse(declarations: $source, source: '$x = \f(false);', specialize: true)->isInvalidated());
        self::assertTrue(self::analyse(declarations: $source, source: '$x = \f(true);', specialize: true)->isInvalidated());
    }

    #[Test]
    public function specializationRejectsUninitializedPredicatesAndCoercion(): void
    {
        $source = 'function f(int $x) { if (\is_int($unknown)) { return true; } return false; }';
        self::assertTrue(self::analyse(declarations: $source, source: '$x = \f(1);', specialize: true)->isInvalidated());
        $source = 'function f(int $x) { return $x; }';
        self::assertTrue(self::analyse(declarations: $source, source: '$x = \f(true);', specialize: true)->isInvalidated());
    }

    #[Test]
    public function specializationRejectsRecursivePathButCanPruneIt(): void
    {
        $source = 'function f(bool $flag): bool { if ($flag) { return \f($flag); } return false; }';
        self::assertTrue(self::analyse(declarations: $source, source: '$x = \f(true);', specialize: true)->isInvalidated());
        self::assertFalse(self::analyse(declarations: $source, source: '$x = \f(false);', specialize: true)->isInvalidated());
    }

    #[Test]
    public function referenceArgumentsRetainGenericSummaryOnly(): void
    {
        $source = 'function f(bool $flag, int &$x): void { if ($flag) { $x = false; } }';
        $state = self::analyse(declarations: $source, source: '$x = 1; \f(true, $x);', specialize: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function lexicalFunctionResolutionComposesImportedAndQualifiedCalls(): void
    {
        $unit = self::block('namespace Vendor { function leaf(bool $x): bool { return $x; } } namespace App { use function Vendor\leaf as alias; function wrap(bool $x): bool { return alias($x); } function relative(bool $x): bool { return namespace\wrap($x); } }');
        $index = InferredFunctionIndex::fromUnit($unit, true);
        self::assertNotNull($index);
        $graph = ControlFlowBuilder::build(self::block('$a = \App\relative(true); $b = \App\relative(false);'));
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer('lexical-functions', new HeapTransferPolicy(inferredFunctions: $index)), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        $state = $states[$graph->exit];
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function lexicalFunctionResolutionDoesNotGuessNamespaceFallback(): void
    {
        $unit = self::block('namespace App { function leaf() { return true; } function wrap() { return leaf(); } }');
        $index = InferredFunctionIndex::fromUnit($unit, true);
        self::assertNotNull($index);
        $call = self::block('\App\wrap();')->statements()[0]->children()[0];
        self::assertInstanceOf(\KaririCode\Parser\Core\AST\Expr\FunctionCallNode::class, $call);
        self::assertNull($index->resolve($call));
        self::assertNull($index->resolveSpecialized($call, []));
    }

    #[Test]
    public function certifiedPredicateWrapperRefinesCallerOnBothEdges(): void
    {
        $source = 'function accepts($x): bool { return \is_int($x); }';
        $state = self::analyse($source, 'if ($flag) { $x = 1; } else { $x = false; } if (\accepts($x)) { $a = $x; $b = false; } else { $a = 1; $b = $x; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function predicateContractRejectsTypedReferenceAndEffectfulWrappers(): void
    {
        foreach ([
            'function accepts(int $x): bool { return \is_int($x); }',
            'function accepts(&$x): bool { return \is_int($x); }',
            'function accepts($x): bool { unknown(); return \is_int($x); }',
            'function accepts($x): bool { return is_int($x); }',
        ] as $source) {
            $state = self::analyse($source, '$x = 1; if (\accepts($x)) { $a = $x; }');
            self::assertTrue($state->isInvalidated(), $source);
        }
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

    private static function analyse(string $declarations, string $source, bool $specialize = false): HeapFlowState
    {
        $index = InferredFunctionIndex::fromGlobalBlock(self::block($declarations), $specialize);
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
