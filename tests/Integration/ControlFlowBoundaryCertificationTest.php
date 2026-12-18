<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ControlFlowBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function statementDepthAndWorkLimits(): void
    {
        $span = Span::zero();
        $empty = new Stmt\BlockNode([], $span);
        $nested = $empty;
        for ($i = 1; $i < 256; ++$i) {
            $nested = new Stmt\BlockNode([$nested], $span);
        }
        self::assertNotNull(ControlFlowBuilder::build($nested));
        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode([$nested], $span)));
        self::assertNotNull(ControlFlowBuilder::build(new Stmt\BlockNode(array_fill(0, 19999, $empty), $span)));
        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode(array_fill(0, 20000, $empty), $span)));
    }

    #[Test]
    public function elseIfFalseEdgesFollowSourceOrder(): void
    {
        $span = Span::zero();
        $a = new VariableNode('$a', $span);
        $b = new VariableNode('$b', $span);
        $c = new VariableNode('$c', $span);
        $empty = new Stmt\BlockNode([], $span);
        $first = new Stmt\IfNode($b, $empty, [], null, $span);
        $second = new Stmt\IfNode($c, $empty, [], null, $span);
        $graph = ControlFlowBuilder::build(new Stmt\BlockNode([new Stmt\IfNode($a, $empty, [$first, $second], null, $span)], $span));
        self::assertNotNull($graph);
        self::assertEdge($graph, $a, $b, FlowEdgeKind::FalseBranch);
        self::assertEdge($graph, $b, $c, FlowEdgeKind::FalseBranch);
    }

    #[Test]
    public function nestedForContinueAndForeachBreakKeepTheirTargets(): void
    {
        $span = Span::zero();
        $outerCondition = new VariableNode('$outer', $span);
        $continue = new Stmt\ContinueNode(new LiteralNode(TokenKind::LiteralInteger, '2', $span), $span);
        $inner = new Stmt\ForStmtNode([], [new VariableNode('$inner', $span)], [], $continue, $span);
        $outer = new Stmt\WhileNode($outerCondition, $inner, $span);
        $break = new Stmt\BreakNode(null, $span);
        $foreach = new Stmt\ForEachNode(new VariableNode('$items', $span), null, new VariableNode('$item', $span), $break, $span);
        $after = new Stmt\EchoNode([new LiteralNode(TokenKind::LiteralInteger, '1', $span)], $span);
        $graph = ControlFlowBuilder::build(new Stmt\BlockNode([$outer, $foreach, $after], $span));
        self::assertNotNull($graph);
        self::assertEdge($graph, $continue, $outerCondition, FlowEdgeKind::Continue_);
        self::assertEdge($graph, $break, $after, FlowEdgeKind::Break_);
    }

    #[Test]
    public function nonCanonicalTransferLevelsAreNotInferred(): void
    {
        $span = Span::zero();
        foreach (['0', '01', '0x1', '2'] as $value) {
            $break = new Stmt\BreakNode(new LiteralNode(TokenKind::LiteralInteger, $value, $span), $span);
            $loop = new Stmt\WhileNode(new VariableNode('$condition', $span), $break, $span);
            self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode([$loop], $span)), $value);
        }
    }

    #[Test]
    public function rejectedSequenceDoesNotVisitRemainingStatements(): void
    {
        $span = Span::zero();
        $nodes = array_fill(0, 1000, new Stmt\NopNode($span));
        $nodes[] = new Stmt\BreakNode(null, $span);
        $checks = 0;
        $budget = self::countingBudget($checks);

        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode($nodes, $span), $budget));
        // Reverse construction rejects the final break immediately.
        self::assertSame(2, $checks);
    }

    #[Test]
    public function impossibleWideSwitchIsRejectedBeforeVisitingEmptyCases(): void
    {
        $span = Span::zero();
        $case = new Stmt\SwitchCaseNode(new LiteralNode(TokenKind::LiteralInteger, '1', $span), [], $span);
        $switch = new Stmt\SwitchNode(new VariableNode('$subject', $span), array_fill(0, 20000, $case), $span);
        $checks = 0;
        $budget = self::countingBudget($checks);

        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode([$switch], $span), $budget));
        self::assertSame(2, $checks);
    }

    #[Test]
    public function casesConsumeWorkEvenWhenTheirBodiesAreEmpty(): void
    {
        $span = Span::zero();
        $case = new Stmt\SwitchCaseNode(new LiteralNode(TokenKind::LiteralInteger, '1', $span), [], $span);
        $switch = new Stmt\SwitchNode(new VariableNode('$subject', $span), array_fill(0, 10000, $case), $span);
        $empty = new Stmt\BlockNode([], $span);
        // Each empty block and case consumes work even if it creates no vertex.
        $nodes = [$switch, ...array_fill(0, 10000, $empty)];
        $checks = 0;
        $budget = self::countingBudget($checks);

        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode($nodes, $span), $budget));
        self::assertSame(10002, $checks);
    }

    #[Test]
    public function impossibleWideExpressionListDoesNotAllocatePartialGraph(): void
    {
        $span = Span::zero();
        $step = new VariableNode('$step', $span);
        $loop = new Stmt\ForStmtNode([], [], array_fill(0, 20000, $step), new Stmt\BlockNode([], $span), $span);
        $checks = 0;
        $budget = self::countingBudget($checks);

        self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode([$loop], $span), $budget));
        // The rejected list is never visited; only a bounded number of
        // surrounding statement checkpoints may occur while unwinding.
        self::assertLessThanOrEqual(3, $checks);
    }

    private static function countingBudget(int &$checks): ResourceBudget
    {
        return new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$checks): bool {
            ++$checks;

            return false;
        }), new DiagnosticBag());
    }

    private static function assertEdge(ControlFlowGraph $graph, Node $from, Node $to, FlowEdgeKind $kind): void
    {
        $source = array_search($from, $graph->vertices, true);
        $target = array_search($to, $graph->vertices, true);
        self::assertIsInt($source);
        self::assertIsInt($target);
        self::assertTrue(in_array(['to' => $target, 'kind' => $kind], $graph->successors($source), true));
    }
}
