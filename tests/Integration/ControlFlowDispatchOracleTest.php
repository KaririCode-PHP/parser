<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\BreakNode;
use KaririCode\Parser\Core\AST\Stmt\ForEachNode;
use KaririCode\Parser\Core\AST\Stmt\ForStmtNode;
use KaririCode\Parser\Core\AST\Stmt\WhileNode;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ControlFlowDispatchOracleTest extends TestCase
{
    #[Test]
    public function forClauseExpressionsExecuteInSourceOrder(): void
    {
        $root = self::parse('for ($a = 1, $b = 2; $c, $d; $e = 3, $f = 4) { continue; } echo 5;');
        $loop = $root->statements()[0];
        self::assertInstanceOf(ForStmtNode::class, $loop);
        self::assertInstanceOf(BlockNode::class, $loop->body());
        $graph = ControlFlowBuilder::build($root);
        self::assertNotNull($graph);
        [$init1, $init2] = $loop->init();
        [$cond1, $cond2] = $loop->condition();
        [$step1, $step2] = $loop->step();
        $body = $loop->body()->statements()[0];
        $after = $root->statements()[1];

        self::assertContains(['to' => self::vertex($graph, $init1), 'kind' => FlowEdgeKind::Next], $graph->successors($graph->entry));
        self::assertEdge($graph, $init1, $init2, FlowEdgeKind::Next);
        self::assertEdge($graph, $init2, $cond1, FlowEdgeKind::Next);
        self::assertEdge($graph, $cond1, $cond2, FlowEdgeKind::Next);
        self::assertEdge($graph, $cond2, $body, FlowEdgeKind::TrueBranch);
        self::assertEdge($graph, $cond2, $after, FlowEdgeKind::FalseBranch);
        self::assertEdge($graph, $body, $step1, FlowEdgeKind::Continue_);
        self::assertEdge($graph, $step1, $step2, FlowEdgeKind::Next);
        self::assertEdge($graph, $step2, $cond1, FlowEdgeKind::Next);
    }

    /** @return iterable<string, array{string, FlowEdgeKind}> */
    public static function nestedTransfers(): iterable
    {
        yield 'break outer' => ['break 2;', FlowEdgeKind::Break_];
        yield 'continue outer' => ['continue 2;', FlowEdgeKind::Continue_];
    }

    #[DataProvider('nestedTransfers')]
    #[Test]
    public function nestedForeachTargetsOuterFor(string $statement, FlowEdgeKind $kind): void
    {
        $root = self::parse('for ($i = 0; $i < 3; $i++) { foreach ($xs as $x) {' . $statement . '} } echo 1;');
        $outer = $root->statements()[0];
        self::assertInstanceOf(ForStmtNode::class, $outer);
        self::assertInstanceOf(BlockNode::class, $outer->body());
        $inner = $outer->body()->statements()[0];
        self::assertInstanceOf(ForEachNode::class, $inner);
        self::assertInstanceOf(BlockNode::class, $inner->body());
        $transfer = $inner->body()->statements()[0];
        $graph = ControlFlowBuilder::build($root);
        self::assertNotNull($graph);
        $step = $outer->step()[0];
        $after = $root->statements()[1];
        self::assertEdge($graph, $inner->iterable(), $inner, FlowEdgeKind::Next);
        self::assertEdge($graph, $inner, $transfer, FlowEdgeKind::Iterate);
        self::assertEdge($graph, $inner, $step, FlowEdgeKind::Exhausted);
        self::assertEdge($graph, $transfer, $kind === FlowEdgeKind::Break_ ? $after : $step, $kind);
    }

    #[Test]
    public function unsupportedTransferLevelsFailClosed(): void
    {
        $span = Span::zero();
        $condition = new LiteralNode(TokenKind::KwTrue, 'true', $span);
        foreach ([
            new VariableNode('$level', $span),
            new LiteralNode(TokenKind::LiteralString, "'1'", $span),
            new LiteralNode(TokenKind::LiteralInteger, '0', $span),
            new LiteralNode(TokenKind::LiteralInteger, '2', $span),
            new LiteralNode(TokenKind::LiteralInteger, '0x1', $span),
        ] as $level) {
            $body = new BlockNode([new BreakNode($level, $span)], $span);
            $root = new BlockNode([new WhileNode($condition, $body, $span)], $span);
            self::assertNull(ControlFlowBuilder::build($root));
        }
        $valid = new BlockNode([new WhileNode($condition, new BlockNode([new BreakNode(null, $span)], $span), $span)], $span);
        self::assertNotNull(ControlFlowBuilder::build($valid));
    }

    private static function parse(string $source): BlockNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }

    private static function vertex(ControlFlowGraph $graph, Node $node): int
    {
        $vertex = array_search($node, $graph->vertices, true);
        self::assertIsInt($vertex);

        return $vertex;
    }

    private static function assertEdge(ControlFlowGraph $graph, Node $from, Node $to, FlowEdgeKind $kind): void
    {
        self::assertContains(['to' => self::vertex($graph, $to), 'kind' => $kind], $graph->successors(self::vertex($graph, $from)));
    }
}
