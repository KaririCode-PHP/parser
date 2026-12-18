<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\InferredMethodEffects;
use KaririCode\Parser\Core\Semantic\MethodDispatchContext;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\NominalPredicateRefinement;
use KaririCode\Parser\Core\Semantic\PredicateRefiner;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MethodEffectSummariesTest extends TestCase
{
    private const string SOURCE = 'class A { public $x; public function flag(): bool { return true; } public function identity($x) { return $x; } public function reset(&$x): void { $x = false; } public static function fixed(): int { return 1; } public function unknown() { $this->x = 1; unknown(); } } class B extends A { public function flag(): bool { return false; } public function reset(&$x): void { $x = 1; } public static function fixed(): int { return 2; } } class C extends A { public function flag(): bool { return unknown(); } }';

    #[Test]
    public function inheritedMethodRetainsUnrelatedHeap(): void
    {
        $state = self::analyse('$a = new A(); $a->x = 1; $b = $a->flag(); $c = $a->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$c')->equivalent(AbstractType::of(Kind::Integer)));
        $override = self::analyse('$a = new B(); $b = $a->flag();');
        self::assertFalse($override->isInvalidated());
        self::assertTrue($override->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function polymorphicReturnJoinsAllTargets(): void
    {
        $state = self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } $x = $a->flag();');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function polymorphicReferenceEffectsJoinFromSameInput(): void
    {
        $state = self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } $x = true; $a->reset($x);');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_, Kind::Integer)));
    }

    #[Test]
    public function argumentProjectionPreservesObjectIdentityAndArrayKeyFacts(): void
    {
        $state = self::analyse('$a = new B(); $b = $a->identity($a); $b->x = true; $y = $a->x; $key = 0; $k = $a->identity($key); $arr = [false]; $v = $arr[$k];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
        self::assertSame([0], $state->types->keyCandidates('$k'));
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function staticDispatchResolvesLexicalAndLateStaticCalls(): void
    {
        $state = self::analyse('$a = A::fixed(); $b = B::fixed();');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        $context = new MethodDispatchContext(scope: 'A', calledClass: 'B');
        $state = self::analyse(source: '$a = self::fixed(); $b = static::fixed();', context: $context);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function unsupportedAlternativeInvalidatesWholeCall(): void
    {
        foreach ([
            'if ($flag) { $a = new A(); } else { $a = new C(); } $x = $a->flag();',
            '$a = new A(); $a->unknown();',
            '$a = new A(); $a->missing();',
            '$a = new A(); $a?->flag();',
            '$a = new A(); $a->reset(1);',
            '$a = new A(); $a->flag(1);',
            '$a = new A(); $a->identity($x = 1);',
            'static::fixed();',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function noThrowEdgeRequiresEveryTargetToBeSupported(): void
    {
        $domain = self::domain();
        $state = self::analyse('$a = new A();');
        $call = self::block('$a->flag();')->statements()[0];
        self::assertNull($domain->transfer(node: $call, input: $state, edge: FlowEdgeKind::Exception));
        $unknown = self::block('$a->unknown();')->statements()[0];
        $result = $domain->transfer(node: $unknown, input: $state, edge: FlowEdgeKind::Exception);
        self::assertInstanceOf(HeapFlowState::class, $result);
        self::assertTrue($result->isInvalidated());
    }

    #[Test]
    public function nominalPredicateNarrowsPolymorphicCallTargets(): void
    {
        $state = self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } if ($a instanceof B) { $x = $a->flag(); } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));

        $state = self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } if (!($a instanceof B)) { $x = $a->flag(); } else { $x = true; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function scalarMethodSpecializationIsContextSensitive(): void
    {
        $parsed = (new PhpParser())->parse('<?php class A { public static function flag(bool $x): int|bool { if ($x) { return 1; } return false; } }');
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);
        $policy = new HeapTransferPolicy(inferredMethods: new InferredMethodEffects(index: $index, specialize: true));
        $graph = ControlFlowBuilder::build(self::block('$a = A::flag(true); $b = A::flag(false);'));
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer('specialized-method', $policy), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        $state = $states[$graph->exit];
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    private static function domain(?MethodDispatchContext $context = null): PhpHeapTransfer
    {
        $index = NominalTypeIndex::fromBlock(self::block(self::SOURCE));
        self::assertNotNull($index);

        return new PhpHeapTransfer('methods', new HeapTransferPolicy(
            allocationProof: static fn(NewNode $node): ?string => $node->class_() instanceof NameNode ? $node->class_()->name() : null,
            declaredProperties: DeclaredPropertyResolver::fromIndex($index),
            inferredMethods: new InferredMethodEffects($index, $context ?? new MethodDispatchContext()),
            predicates: new PredicateRefiner(new NominalPredicateRefinement($index)),
        ));
    }

    private static function analyse(string $source, ?MethodDispatchContext $context = null): HeapFlowState
    {
        $graph = ControlFlowBuilder::build(self::block($source));
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: self::domain($context), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }
}
