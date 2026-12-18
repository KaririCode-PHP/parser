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

/**
 * ReceiverMethodExecution's limits at their exact values: 256 units of
 * work (a method entered, a statement, a value, a path taken), 16 methods
 * deep, 64 pending paths. And what ends a transfer: recursion, a statement
 * it does not model, a call it cannot resolve.
 */
final class MutationReceiverExecutionEdgesTest extends TestCase
{
    #[Test]
    public function theWorkBudgetIsExact(): void
    {
        // run(): 1 + 2 + 2 + 2 + 1 units around h(), which costs 2 + 1 + 2 * 61 + 1: 256 in all.
        $source = static fn(string $extra): string => 'class A { public $x; public function run(): void { $this->h(); $this->h(); $this->x = 1; ' . $extra . '} private function h(): void { ' . \str_repeat('$this->x = 1; ', 61) . '} }';

        self::assertIntegerX(self::analyse('$a = new A(); $a->run(); $x = $a->x;', $source('')));
        self::assertTrue(self::analyse('$a = new A(); $a->run(); $x = $a->x;', $source(';'))->isInvalidated());
    }

    #[Test]
    public function theWorkBudgetIsExactAlongConditionalPaths(): void
    {
        $source = static fn(string $extra): string => 'class A { public $x; public function run(bool $f): void { if ($f) { return; } $this->h(); $this->h(); $this->x = 1; ' . $extra . '} private function h(): void { ' . \str_repeat('$this->x = 1; ', 60) . '} }';

        self::assertIntegerX(self::analyse('$a = new A(); $a->run(false); $x = $a->x;', $source(';')));
        self::assertTrue(self::analyse('$a = new A(); $a->run(false); $x = $a->x;', $source(';;'))->isInvalidated());
    }

    #[Test]
    public function thePendingPathLimitIsExact(): void
    {
        // Each undecided `if ($this->pN) { return; }` leaves a path pending: 63 ifs, 64 paths.
        $source = static function (int $ifs): array {
            $properties = $sets = $body = '';

            for ($i = 0; $i < $ifs; ++$i) {
                $properties .= "public \$p{$i}; ";
                $sets .= "\$a->p{$i} = \$t; ";
                $body .= "if (\$this->p{$i}) { return; } ";
            }

            // The body holds the ifs alone: AutomaticFunctionEffects takes at most 64 statements.
            return ['if ($g) { $t = true; } else { $t = false; } $a = new A(); ' . $sets . '$a->run();', "class A { {$properties}public function run(): void { {$body}} }"];
        };

        self::assertFalse(self::analyse(...$source(63))->isInvalidated());
        self::assertTrue(self::analyse(...$source(64))->isInvalidated());
    }

    #[Test]
    public function theCallDepthLimitIsExact(): void
    {
        $source = 'class A {';

        for ($i = 0; $i < 17; ++$i) {
            $source .= 'public function m' . $i . '() { return $this->m' . ($i + 1) . '(); }';
        }

        $source .= 'public function m17() { return true; }}';
        // Seventeen methods deep from m1, sixteen from m2.
        self::assertTrue(self::analyse('$a = new A(); $a->m1();', $source)->isInvalidated());
        self::assertFalse(self::analyse('$a = new A(); $a->m2();', $source)->isInvalidated());
    }

    #[Test]
    public function anEmptyStatementDoesNotEndTheBody(): void
    {
        self::assertIntegerX(self::analyse('$a = new A(); $a->run(); $x = $a->x;', 'class A { public $x; public function run(): void { ; $this->x = 1; } }'));
    }

    #[Test]
    public function recursionIsRefusedEvenWhenItWouldEnd(): void
    {
        $source = 'class A { public $x; public function run(): void { if ($this->x) { $this->x = false; $this->run(); } } }';

        self::assertTrue(self::analyse('$a = new A(); $a->x = true; $a->run(); $x = $a->x;', $source)->isInvalidated());
    }

    #[Test]
    public function whatTheInterpreterCannotFollowEndsTheTransfer(): void
    {
        foreach ([
            'class A { public $x; public function run(): void { $this->x = 1; $y = 1; } }',
            'class A { public $x; public function run(): void { $this->x = 1; $this->missing()->run(); } }',
            'class A { public $x; public function run(): void { $this->x = static::missing(); } }',
            'class A { public $x; public function run(): void { $this->x = static::v(); } protected static function v() { unknown(); return 1; } }',
        ] as $source) {
            self::assertTrue(self::analyse('$a = new A(); $a->run();', $source)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function aStaticCallTakesItsArgumentsByPosition(): void
    {
        $source = 'class A { public $x; public function run(): void { $this->x = static::v(1, true); } protected static function v(int $i, bool $j): bool { return $j; } }';
        $state = self::analyse('$a = new A(); $a->run(); $x = $a->x;', $source);

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function theResultOfAStaticCallCannotThrow(): void
    {
        // A result that may throw would take the call to the catch, whose state is unknown.
        $source = 'class A { public $x; public function run(): int { $this->x = 1; return static::v(); } protected static function v(): int { return 1; } }';
        $state = self::analyse('$a = new A(); try { $v = $a->run(); } catch (\Exception $e) { $v = "c"; }', $source);

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$v')->equivalent(AbstractType::of(Kind::Integer)));
    }

    private static function assertIntegerX(HeapFlowState $state): void
    {
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    private static function analyse(string $source, string $declarations): HeapFlowState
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
