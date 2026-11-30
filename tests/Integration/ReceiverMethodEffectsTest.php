<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\NewNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AbstractType;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\DataFlowSolver;
use KaririCode\Parser\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Semantic\HeapFlowState;
use KaririCode\Parser\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Semantic\InferredMethodEffects;
use KaririCode\Parser\Semantic\NominalTypeIndex;
use KaririCode\Parser\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\TestCase;

final class ReceiverMethodEffectsTest extends TestCase
{
    private const string SOURCE = 'class A { private int $x; public function set(int $v): static { $this->x = $v; return $this; } public function get(): int { return $this->x; } public function reset(): void { $this->x = 1; } public function copy(): self { return $this; } } class B extends A { public bool $x; }';

    public function testFluentSetterPreservesReceiverAndPrivateSlot(): void
    {
        $state = self::analyse('$a = new B(); $a->x = true; $b = $a->set(7); $v = $b->get(); $w = $a->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertSame('b', $state->types->typeOf('$b')->exactClass());
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$w')->equivalent(AbstractType::of(Kind::True_)));
    }

    public function testReturnThisWithSelfTypePreservesConcreteSubclass(): void
    {
        $state = self::analyse('$a = new B(); $b = $a->copy();');
        self::assertFalse($state->isInvalidated());
        self::assertSame('b', $state->types->typeOf('$b')->exactClass());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
    }

    public function testStatementCallMutatesReceiverAndPreservesUnrelatedObject(): void
    {
        $state = self::analyse('$a = new B(); $b = new B(); $b->x = true; $a->reset(); $x = $a->get(); $y = $b->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    public function testRejectsUninitializedReadAndCoercion(): void
    {
        self::assertTrue(self::analyse('$a = new B(); $x = $a->get();')->isInvalidated());
        self::assertTrue(self::analyse('$a = new B(); $a->set(true);')->isInvalidated());
        self::assertTrue(self::analyse('$a = new B(); $a->set($unknown);')->isInvalidated());
    }

    public function testRejectsUnsupportedReceiverEffectsWithoutPartialTransfer(): void
    {
        foreach ([
            'class A { public int $x; public function f() { $this->x = 1; unknown(); } }',
            'class A { public readonly int $x; public function f() { $this->x = 1; } }',
            'class A { public int $x { get => 1; } public function f() { $this->x = 1; } }',
            'class A { public function f() { $this->unknown = 1; } }',
            'class A { public function f() { return $this; yield 1; } }',
        ] as $source) {
            self::assertTrue(self::analyse('$a = new A(); $a->f();', $source)->isInvalidated(), $source);
        }
    }

    public function testReceiverDependentPolymorphismRemainsConservative(): void
    {
        self::assertTrue(self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } $a->reset();')->isInvalidated());
    }

    public function testRejectsIncompatibleReturnAfterPropertyWrite(): void
    {
        $source = 'class A { public $x; public function f(): int { $this->x = 1; return $this; } }';
        self::assertTrue(self::analyse('$a = new A(); $a->f();', $source)->isInvalidated());
    }

    private static function analyse(string $source, string $declarations = self::SOURCE): HeapFlowState
    {
        $index = NominalTypeIndex::fromBlock(self::block($declarations));
        self::assertNotNull($index);
        $policy = new HeapTransferPolicy(
            allocationProof: static fn(NewNode $node): ?string => $node->class_() instanceof NameNode ? $node->class_()->name() : null,
            declaredProperties: DeclaredPropertyResolver::fromIndex($index),
            inferredMethods: new InferredMethodEffects($index),
        );
        $graph = ControlFlowBuilder::build(self::block($source));
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer('receiver', $policy), initial: HeapFlowState::empty());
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
