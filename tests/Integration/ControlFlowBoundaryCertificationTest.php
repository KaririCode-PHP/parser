<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\ControlFlowGraph;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\TestCase;

final class ControlFlowBoundaryCertificationTest extends TestCase
{
    public function testStatementDepthAndWorkLimits(): void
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

    public function testElseIfFalseEdgesFollowSourceOrder(): void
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

    public function testNestedForContinueAndForeachBreakKeepTheirTargets(): void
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

    public function testNonCanonicalTransferLevelsAreNotInferred(): void
    {
        $span = Span::zero();
        foreach (['0', '01', '0x1', '2'] as $value) {
            $break = new Stmt\BreakNode(new LiteralNode(TokenKind::LiteralInteger, $value, $span), $span);
            $loop = new Stmt\WhileNode(new VariableNode('$condition', $span), $break, $span);
            self::assertNull(ControlFlowBuilder::build(new Stmt\BlockNode([$loop], $span)), $value);
        }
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
