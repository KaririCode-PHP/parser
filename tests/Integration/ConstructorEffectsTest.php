<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\InferredMethodEffects;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\ReceiverConstructorEffects;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConstructorEffectsTest extends TestCase
{
    #[Test]
    public function constructorInitializesInheritedPrivateSlotAndCapturesOldTarget(): void
    {
        $classes = 'class A { private int $x; public function __construct(int $x) { $this->x = $x; } public function get(): int { return $this->x; } } class B extends A {}';
        $state = self::analyse($classes, '$a = 1; $a = new B($a); $x = $a->get();');
        self::assertFalse($state->isInvalidated());
        self::assertSame('b', $state->types->typeOf('$a')->exactClass());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function unsupportedConstructorsFailClosed(): void
    {
        foreach ([
            'class A { private function __construct() {} }',
            'class A { public function __construct() { unknown(); } }',
            'class A { public function __construct(public int $x = 1) {} }',
            'class A { public function __construct() {} public function __destruct() {} }',
            'class A { public function __construct(int $x) {} }',
            'class A { public int $x = 1; public function __construct() {} }',
        ] as $classes) {
            self::assertTrue(self::analyse($classes, '$a = new A();')->isInvalidated(), $classes);
        }
    }

    private static function analyse(string $classes, string $source): HeapFlowState
    {
        $index = NominalTypeIndex::fromBlock(self::block($classes));
        self::assertNotNull($index);
        $graph = ControlFlowBuilder::build(self::block($source));
        self::assertNotNull($graph);
        $policy = new HeapTransferPolicy(inferredMethods: new InferredMethodEffects($index), constructors: new ReceiverConstructorEffects($index));
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer('constructor', $policy), initial: HeapFlowState::empty());
        self::assertNotNull($states);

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
