<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\InferredMethodEffects;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReceiverMethodEffectsTest extends TestCase
{
    private const string SOURCE = 'class A { private int $x; public function set(int $v): static { $this->x = $v; return $this; } public function get(): int { return $this->x; } public function reset(): void { $this->x = 1; } public function copy(): self { return $this; } } class B extends A { public bool $x; }';

    #[Test]
    public function fluentSetterPreservesReceiverAndPrivateSlot(): void
    {
        $state = self::analyse('$a = new B(); $a->x = true; $b = $a->set(7); $v = $b->get(); $w = $a->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertSame('b', $state->types->typeOf('$b')->exactClass());
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$w')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function returnThisWithSelfTypePreservesConcreteSubclass(): void
    {
        $state = self::analyse('$a = new B(); $b = $a->copy();');
        self::assertFalse($state->isInvalidated());
        self::assertSame('b', $state->types->typeOf('$b')->exactClass());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
    }

    #[Test]
    public function statementCallMutatesReceiverAndPreservesUnrelatedObject(): void
    {
        $state = self::analyse('$a = new B(); $b = new B(); $b->x = true; $a->reset(); $x = $a->get(); $y = $b->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function rejectsUninitializedReadAndCoercion(): void
    {
        self::assertTrue(self::analyse('$a = new B(); $x = $a->get();')->isInvalidated());
        self::assertTrue(self::analyse('$a = new B(); $a->set(true);')->isInvalidated());
        self::assertTrue(self::analyse('$a = new B(); $a->set($unknown);')->isInvalidated());
    }

    #[Test]
    public function rejectsUnsupportedReceiverEffectsWithoutPartialTransfer(): void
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

    #[Test]
    public function receiverDependentPolymorphismJoinsEffects(): void
    {
        self::assertFalse(self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } $a->reset();')->isInvalidated());
    }

    #[Test]
    public function rejectsIncompatibleReturnAfterPropertyWrite(): void
    {
        $source = 'class A { public $x; public function f(): int { $this->x = 1; return $this; } }';
        self::assertTrue(self::analyse('$a = new A(); $a->f();', $source)->isInvalidated());
    }

    #[Test]
    public function privateHelperEffectsAndFluentReturnAreTransitive(): void
    {
        $source = 'class A { private int $x; public function set(int $v): static { $this->store($v); return $this; } private function store(int $v): void { $this->x = $v; } public function get(): int { return $this->x; } } class B extends A { public bool $x; public function store(int $v): void { $this->x = false; } }';
        $state = self::analyse('$a = new B(); $a->x = true; $b = $a->set(7); $x = $b->get(); $y = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function overriddenHelperUsesConcreteReceiverDispatch(): void
    {
        $source = 'class A { public $x; public function run(): void { $this->helper(); } protected function helper(): void { $this->x = 1; } } class B extends A { protected function helper(): void { $this->x = false; } }';
        $state = self::analyse('$a = new B(); $a->run(); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function internalFluentChainAndReturnedGetterComposeInOrder(): void
    {
        $source = 'class A { public int $x; public function run(): int { return $this->set(1)->set(2)->get(); } public function set(int $x): static { $this->x = $x; return $this; } public function get(): int { return $this->x; } }';
        $state = self::analyse('$a = new A(); $r = $a->run(); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$r')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function staticLeafCallsRespectLateStaticBinding(): void
    {
        $source = 'class A { public $x; public function run(): void { $this->x = static::value(); } protected static function value(): int|bool { return 1; } } class B extends A { protected static function value(): int|bool { return false; } }';
        $state = self::analyse('$a = new B(); $a->run(); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function nestedPropertyArgumentsCaptureBeforeCalleeMutation(): void
    {
        $source = 'class A { public $x; public $y; public function run(): void { $this->x = true; $this->helper($this->x); } private function helper(bool $old): void { $this->x = false; $this->y = $old; } }';
        $state = self::analyse('$a = new A(); $a->run(); $x = $a->x; $y = $a->y;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function recursiveUnknownAndNonReceiverChainsRemainConservative(): void
    {
        foreach ([
            'class A { public function run() { $this->run(); } }',
            'class A { public function run() { $this->helper(); } private function helper() { $this->run(); } }',
            'class A { public $x; public function run() { $this->x = 1; $this->missing(); } }',
            'class A { public function run() { $this->scalar()->run(); } private function scalar() { return 1; } }',
            'class A { public function run() { $this->helper(1); } private function helper(&$x) { $x = false; } }',
        ] as $source) {
            self::assertTrue(self::analyse('$a = new A(); $a->run();', $source)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function transitiveDepthBudgetRejectsLongChains(): void
    {
        $source = 'class A {';

        for ($i = 0; $i < 17; ++$i) {
            $source .= 'public function m' . $i . '() { return $this->m' . ($i + 1) . '(); }';
        }

        $source .= 'public function m17() { return true; }}';
        self::assertTrue(self::analyse('$a = new A(); $a->m0();', $source)->isInvalidated());
        self::assertFalse(self::analyse('$a = new A(); $a->m2();', $source)->isInvalidated());
    }

    #[Test]
    public function conditionalWritesJoinAndPreserveFluentIdentity(): void
    {
        $source = 'class A { public $x; public function set(bool $flag): static { if ($flag) { $this->x = 1; } else { $this->x = false; } return $this; } }';
        $state = self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); $b = $a->set($f); $x = $b->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function conditionalPreservesUnchangedSlotAndUnrelatedReceiver(): void
    {
        $source = 'class A { public $x; public function update(bool $flag): void { if ($flag) { $this->x = false; } } }';
        $state = self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); $b = new A(); $a->x = 1; $b->x = true; $a->update($f); $x = $a->x; $y = $b->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function earlyReturnsAndNestedCallsJoinNormalOutcomes(): void
    {
        $source = 'class A { public $x; public function run(bool $flag): int|bool { if ($flag) { $this->set(); return true; } $this->x = false; return 1; } private function set(): void { $this->x = 1; } }';
        $state = self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); $r = $a->run($f); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$r')->equivalent(AbstractType::of(Kind::True_, Kind::Integer)));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function propertyConditionPrunesDeadUnknownCall(): void
    {
        $source = 'class A { private bool $flag; public $x; public function run(): void { $this->flag = false; if ($this->flag) { unknown(); } elseif (!$this->flag) { $this->x = 1; } else { unknown(); } } }';
        $state = self::analyse('$a = new A(); $a->run(); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function uninitializedConditionalPropertyAndUnsupportedPathFailClosed(): void
    {
        foreach ([
            'class A { public $x; private bool $flag; public function run() { if ($this->flag) { $this->x = 1; } } }',
            'class A { public $x; public function run(bool $flag) { if ($flag) { $this->x = 1; } else { unknown(); } } }',
            'class A { public $x; public function run(bool $flag): int { if ($flag) { $this->x = 1; return 1; } } }',
            'class A { public $x; public function run(bool $flag) { if ($flag) { $this->x = 1; } else { while ($flag) {} } } }',
        ] as $source) {
            $call = str_contains($source, 'run(bool') ? '$a->run($f);' : '$a->run();';
            self::assertTrue(self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); ' . $call, $source)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function conditionalInitializationOnOnlyOnePathCannotProveRead(): void
    {
        $source = 'class A { public int $x; public function run(bool $flag): int { if ($flag) { $this->x = 1; } return $this->x; } }';
        self::assertTrue(self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); $a->run($f);', $source)->isInvalidated());
    }

    #[Test]
    public function conditionalPathBudgetIsSharedWithNestedCalls(): void
    {
        $parameters = [];
        $arguments = [];
        $body = '';
        $caller = '$a = new A(); ';

        for ($i = 0; $i < 10; ++$i) {
            $name = '$f' . $i;
            $parameters[] = 'bool ' . $name;
            $arguments[] = $name;
            $body .= 'if (' . $name . ') { $this->set(); } else { $this->set(); } ';
            $caller .= 'if ($flag' . $i . ') { ' . $name . ' = true; } else { ' . $name . ' = false; } ';
        }

        $source = 'class A { public $x; public function run(' . implode(', ', $parameters) . ') { ' . $body . '} private function set() { $this->x = 1; } }';
        $caller .= '$a->run(' . implode(', ', $arguments) . ');';
        self::assertTrue(self::analyse($caller, $source)->isInvalidated());
    }

    #[Test]
    public function parameterPredicateEnablesTypedWriteWithoutNarrowingCaller(): void
    {
        $source = 'class A { public int $x; public function set(int|null $value): void { if (\is_int($value)) { $this->x = $value; } else { $this->x = 1; } } }';
        $state = self::analyse('if ($flag) { $v = 1; } else { $v = null; } $a = new A(); $a->set($v); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::Integer, Kind::Null_)));
    }

    #[Test]
    public function repeatedParameterGuardPreservesCorrelationAlongPath(): void
    {
        $source = 'class A { public $x; public function run(bool $flag): void { if ($flag) { if (!$flag) { unknown(); } $this->x = true; } else { $this->x = false; } } }';
        $state = self::analyse('if ($flag) { $f = true; } else { $f = false; } $a = new A(); $a->run($f); $x = $a->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function unknownParameterPredicateRemainsConservative(): void
    {
        $source = 'class A { public $x; public function run(bool $flag): void { if (unknown($flag)) { $this->x = true; } } }';
        self::assertTrue(self::analyse('$a = new A(); $a->run(true);', $source)->isInvalidated());
        $source = 'class A { public $x; public function run(): void { if (\is_int($missing)) { $this->x = true; } } }';
        self::assertTrue(self::analyse('$a = new A(); $a->run();', $source)->isInvalidated());
    }

    #[Test]
    public function polymorphicWritesRetainUnchangedRegionAlternatives(): void
    {
        $source = 'class A { public $x; public function change(): bool { $this->x = false; return true; } } class B extends A { public function change(): bool { $this->x = 1; return false; } }';
        $state = self::analyse('$a = new A(); $b = new B(); $a->x = true; $b->x = true; if ($flag) { $r = $a; } else { $r = $b; } $v = $r->change(); $x = $a->x; $y = $b->x;', $source);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        $bound = AbstractType::of(...[Kind::True_, Kind::False_, Kind::Integer]);
        self::assertTrue($state->types->typeOf('$x')->equivalent($bound));
        self::assertTrue($state->types->typeOf('$y')->equivalent($bound));
    }

    #[Test]
    public function polymorphicUnknownTargetRejectsWholeTransfer(): void
    {
        $source = 'class A { public $x; public function change(): void { $this->x = false; } } class B extends A { public function change(): void { unknown(); } }';
        self::assertTrue(self::analyse('if ($flag) { $a = new A(); } else { $a = new B(); } $a->change();', $source)->isInvalidated());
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
