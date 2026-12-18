<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\PhpArrayValues;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PhpArrayValues on the arrays it tracks and the ones it refuses: the
 * nesting limit (ArraySnapshot::MAX_DEPTH, 8) at its exact value, keys,
 * values that are not literals or locals, reads through elements of
 * unknown shape, and arrays that hold references.
 */
final class MutationArrayValuesEdgesTest extends TestCase
{
    #[Test]
    public function theNestingLimitIsExact(): void
    {
        $values = new PhpArrayValues();
        $deepest = self::literal(\str_repeat('[', 8) . '1' . \str_repeat(']', 8));
        $deeper = self::literal(\str_repeat('[', 9) . '1' . \str_repeat(']', 9));

        self::assertNotNull($values->literal($deepest, HeapFlowState::empty()));
        self::assertNotNull($values->cell($deepest, HeapFlowState::empty()));
        self::assertNull($values->literal($deeper, HeapFlowState::empty()));
        self::assertNull($values->cell($deeper, HeapFlowState::empty()));
    }

    #[Test]
    public function implicitKeysFollowEachOther(): void
    {
        $array = (new PhpArrayValues())->literal(self::literal('[1, "a"]'), HeapFlowState::empty());

        self::assertNotNull($array);
        self::assertTrue($array->readPath([1])?->type->equivalent(AbstractType::of(Kind::String_)));
    }

    #[Test]
    public function onlyLiteralsAndLocalsEnterAnArray(): void
    {
        self::assertNull((new PhpArrayValues())->literal(self::literal('[new A]'), HeapFlowState::empty()));
    }

    #[Test]
    public function anObjectThatMayAliasAnythingStaysOut(): void
    {
        // As ReceiverEntryState binds an object parameter: its points are unknown.
        $state = HeapFlowState::empty()->assign(name: '$p', type: AbstractType::exactObject('a'), value: PointsToSet::unknown());

        self::assertNull((new PhpArrayValues())->literal(self::literal('[$p]'), $state));
    }

    #[Test]
    public function readsThroughTrackedArrays(): void
    {
        $values = new PhpArrayValues();
        $scalar = $values->cell(self::access('$a[0]'), self::state('$a = [1];'));
        $nested = $values->cell(self::access('$a[0]'), self::state('$a = [[1]];'));

        self::assertTrue($scalar?->type->equivalent(AbstractType::of(Kind::Integer)));
        self::assertNotNull($nested?->array);
        // An element that may be an array whose shape is lost is not read.
        self::assertNull($values->cell(self::access('$a[0]'), self::state('if ($c) { $a = [[1]]; } else { $a = [1]; }')));
    }

    #[Test]
    public function accessPathsStopAtUnknownKeysAndTheNestingLimit(): void
    {
        $values = new PhpArrayValues();

        self::assertSame(['$a', \array_fill(0, 8, 0)], $values->accessPath(self::access('$a' . \str_repeat('[0]', 8))));
        self::assertNull($values->accessPath(self::access('$a' . \str_repeat('[0]', 9))));
        self::assertNull($values->accessPath(self::access('$a[$x][0]')));
    }

    #[Test]
    public function finiteKeysReadOnlyTrackedArraysWithoutReferences(): void
    {
        $values = new PhpArrayValues();
        $keys = 'if ($c) { $k = 0; } else { $k = 1; } ';

        self::assertNull($values->cell(self::access('$u[$k]'), self::state($keys)));
        self::assertNull($values->cell(self::access('$a[$k]'), self::state('$x = 1; $a = [&$x, 2]; ' . $keys)));
    }

    #[Test]
    public function readsOfArraysWithReferences(): void
    {
        $values = new PhpArrayValues();
        $state = self::state('$x = 1; $a = [&$x, 2];');

        self::assertTrue($values->cell(self::access('$a[1]'), $state)?->type->equivalent(AbstractType::of(Kind::Integer)));
        self::assertNull($values->cell(self::access('$a[5]'), $state));
    }

    #[Test]
    public function referenceSourcesAreNestedArraysOfArraysWithReferences(): void
    {
        $values = new PhpArrayValues();
        $references = self::state('$x = 1; $a = [&$x, [2]];');

        self::assertSame(['$a', [1]], $values->referenceArraySource(self::access('$a[1]'), $references));
        self::assertNull($values->referenceArraySource(self::access('$a[5]'), $references));
        self::assertNull($values->referenceArraySource(self::access('$a[0]'), self::state('$a = [[1]];')));
        self::assertNull($values->referenceArraySource(self::access('$u[0]'), self::state('$z = 1;')));
    }

    private static function literal(string $code): ArrayLiteralNode
    {
        $node = self::expression($code);
        self::assertInstanceOf(ArrayLiteralNode::class, $node);

        return $node;
    }

    private static function access(string $code): ArrayAccessNode
    {
        $node = self::expression($code);
        self::assertInstanceOf(ArrayAccessNode::class, $node);

        return $node;
    }

    private static function expression(string $code): Node
    {
        $ast = (new PhpParser())->parse('<?php ' . $code . ';', new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(BlockNode::class, $ast);
        $statement = $ast->children()[0];
        self::assertInstanceOf(ExpressionStmtNode::class, $statement);

        return $statement->expression();
    }

    private static function state(string $source): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer(scopeId: 'values', policy: new HeapTransferPolicy(), trackLocalReferences: true), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertFalse($states[$graph->exit]->isInvalidated(), $source);

        return $states[$graph->exit];
    }
}
