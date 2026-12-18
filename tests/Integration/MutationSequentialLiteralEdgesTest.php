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
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PhpSequentialArrayLiteral, an array literal whose items assign locals:
 * its nesting (8 literals) and node (512) limits at their exact values,
 * and the writes and spreads it refuses, after which the transfer gives
 * up on the state.
 */
final class MutationSequentialLiteralEdgesTest extends TestCase
{
    #[Test]
    public function theNestingLimitIsExact(): void
    {
        $state = self::analyse('$a = [[[[[[[[($x = 1)]]]]]]]]; $p = $a[0][0][0][0][0][0][0][0];');

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue(self::analyse('$a = [[[[[[[[[($x = 1)]]]]]]]]];')->isInvalidated());
    }

    #[Test]
    public function theNodeLimitIsExact(): void
    {
        // The literal, an assigning item (4 nodes), a keyed one (3) and two literals of 125 zeros (252 each): 512 nodes.
        $zeros = \implode(', ', \array_fill(0, 125, '0'));
        $state = self::analyse("\$a = [(\$x = 1), 'k' => 0, [{$zeros}], [{$zeros}]]; \$p = \$a['k'];");

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::Integer)));
        // One key more: 513 nodes.
        self::assertTrue(self::analyse("\$a = [(\$x = 1), 'k' => 0, [{$zeros}], ['j' => 0, " . \substr($zeros, 3) . ']];')->isInvalidated());
    }

    #[Test]
    public function onlyPlainWritesToIndependentLocalsAreEvaluated(): void
    {
        foreach ([
            '$x = "a"; $a = [($x .= "b")];',
            '$a = [($b[0] = 1)];',
            '$y = &$x; $a = [($x = 1)];',
            '$v = 1; $x = [&$v]; $a = [($x = 2)];',
            '$a = [($x = $y = 1)];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    #[Test]
    public function onlyATrackedArrayIsSpread(): void
    {
        self::assertTrue(self::analyse('$y = 1; $a = [($x = 1), ...$y];')->isInvalidated());
        self::assertFalse(self::analyse('$y = [1]; $a = [($x = 1), ...$y];')->isInvalidated());
    }

    private static function analyse(string $source): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $policy = new HeapTransferPolicy(literalOrderProof: static fn(): bool => true);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer(scopeId: 'literal', policy: $policy, trackLocalReferences: true), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
