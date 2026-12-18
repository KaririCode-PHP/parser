<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ControlFlowBoundaryContractsTest extends TestCase
{
    #[Test]
    public function forWithoutConditionHasNoFalseExitAndContinueRunsSteps(): void
    {
        $graph = self::graph('for ($i = 0; ; $i++, $j++) { continue; } echo 1;');
        $init = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $decision = self::target($graph, $init, FlowEdgeKind::Next);
        self::assertNull($graph->vertices[$decision]);
        $body = self::target($graph, $decision, FlowEdgeKind::TrueBranch);
        self::assertSame([['to' => $body, 'kind' => FlowEdgeKind::TrueBranch]], $graph->successors($decision));
        self::assertInstanceOf(Stmt\ContinueNode::class, $graph->vertices[$body]);
        $stepOne = self::target($graph, $body, FlowEdgeKind::Continue_);
        $stepTwo = self::target($graph, $stepOne, FlowEdgeKind::Next);
        self::assertNotSame($stepOne, $stepTwo);
        self::assertSame($decision, self::target($graph, $stepTwo, FlowEdgeKind::Next));
        self::assertNotContains($graph->exit, $graph->reachable());
    }

    #[Test]
    public function haltCompilerEndsTheFileLikeAStatement(): void
    {
        $graph = self::graph("echo 1; __halt_compiler(); PK\x03\x04 <?php echo 2;");
        $echo  = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $halt  = self::target($graph, $echo, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\HaltCompilerNode::class, $graph->vertices[$halt]);
        self::assertSame($graph->exit, self::target($graph, $halt, FlowEdgeKind::Next));
    }

    #[Test]
    public function inlineHtmlIsAStatementOfTheFlow(): void
    {
        $graph  = self::graph("echo 1; ?>\n<p>x</p>\n<?php echo 2;");
        $first  = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $html   = self::target($graph, $first, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\InlineHtmlNode::class, $graph->vertices[$html]);
        $second = self::target($graph, $html, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$second]);
        self::assertSame($graph->exit, self::target($graph, $second, FlowEdgeKind::Next));
    }

    #[Test]
    public function foreachContinueDoesNotReevaluateIterable(): void
    {
        $graph = self::graph('foreach (source() as $value) { continue; } echo 1;');
        $iterable = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $iterator = self::target($graph, $iterable, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\ForEachNode::class, $graph->vertices[$iterator]);
        $body = self::target($graph, $iterator, FlowEdgeKind::Iterate);
        self::assertSame($iterator, self::target($graph, $body, FlowEdgeKind::Continue_));
        self::assertNotSame($iterable, $iterator);
        $after = self::target($graph, $iterator, FlowEdgeKind::Exhausted);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$after]);
        self::assertSame($graph->exit, self::target($graph, $after, FlowEdgeKind::Next));
    }

    #[Test]
    public function nestedBreakAndContinueSelectOuterLoop(): void
    {
        $graph = self::graph('while ($outer) { while ($inner) { if ($flag) { break 2; } continue 2; } } echo 1;');
        $outer = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $inner = self::target($graph, $outer, FlowEdgeKind::TrueBranch);
        $condition = self::target($graph, $inner, FlowEdgeKind::TrueBranch);
        $break = self::target($graph, $condition, FlowEdgeKind::TrueBranch);
        $continue = self::target($graph, $condition, FlowEdgeKind::FalseBranch);
        self::assertInstanceOf(Stmt\BreakNode::class, $graph->vertices[$break]);
        self::assertInstanceOf(Stmt\ContinueNode::class, $graph->vertices[$continue]);
        self::assertSame(self::target($graph, $outer, FlowEdgeKind::FalseBranch), self::target($graph, $break, FlowEdgeKind::Break_));
        self::assertSame($outer, self::target($graph, $continue, FlowEdgeKind::Continue_));
        self::assertSame($outer, self::target($graph, $inner, FlowEdgeKind::FalseBranch));
    }

    #[Test]
    public function returnTraversesFinallyButCannotReachNormalContinuation(): void
    {
        $graph = self::graph('try { return; } finally { echo 1; } echo 2;');
        $return = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\ReturnNode::class, $graph->vertices[$return]);
        $finally = self::target($graph, $return, FlowEdgeKind::Return_);
        self::assertSame([['to' => $finally, 'kind' => FlowEdgeKind::Return_]], $graph->successors($return));
        self::assertInstanceOf(Stmt\FinallyNode::class, $graph->vertices[$finally]);
        $cleanup = self::target($graph, $finally, FlowEdgeKind::FinallyEnter);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$cleanup]);
        self::assertSame($graph->exit, self::target($graph, $cleanup, FlowEdgeKind::Next));
        self::assertCount(5, $graph->reachable());
    }

    #[Test]
    public function catchMissPreservesSourceOrderAndFinally(): void
    {
        $graph = self::graph('try { work(); } catch (A $a) { return; } catch (B $b) { return; } finally { cleanup(); }');
        $work = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $first = self::target($graph, $work, FlowEdgeKind::Exception);
        $second = self::target($graph, $first, FlowEdgeKind::CatchMiss);
        $firstNode = $graph->vertices[$first];
        $secondNode = $graph->vertices[$second];
        self::assertInstanceOf(Stmt\CatchNode::class, $firstNode);
        self::assertInstanceOf(Stmt\CatchNode::class, $secondNode);
        self::assertLessThan($secondNode->span()->start->offset, $firstNode->span()->start->offset);
        $finally = self::target($graph, $second, FlowEdgeKind::CatchMiss);
        self::assertInstanceOf(Stmt\FinallyNode::class, $graph->vertices[$finally]);
        self::assertSame($finally, self::target($graph, $work, FlowEdgeKind::Next));
        foreach ([$first, $second] as $catch) {
            $return = self::target($graph, $catch, FlowEdgeKind::CatchMatch);
            self::assertSame($finally, self::target($graph, $return, FlowEdgeKind::Return_));
        }
    }

    #[Test]
    public function doWhileEntersBodyBeforeTestingCondition(): void
    {
        $graph = self::graph('do { echo 1; } while ($flag); echo 2;');
        $body = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$body]);
        $condition = self::target($graph, $body, FlowEdgeKind::Next);
        self::assertSame($body, self::target($graph, $condition, FlowEdgeKind::TrueBranch));
        $after = self::target($graph, $condition, FlowEdgeKind::FalseBranch);
        self::assertNotSame($body, $after);
        self::assertSame($graph->exit, self::target($graph, $after, FlowEdgeKind::Next));
    }

    #[Test]
    public function switchDefaultInMiddleDoesNotInterruptCaseSearch(): void
    {
        $graph = self::graph('switch ($x) { case 1: echo 1; default: echo 2; case 3: break; } echo 4;');
        $subject = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $first = self::target($graph, $subject, FlowEdgeKind::Next);
        $last = self::target($graph, $first, FlowEdgeKind::CaseMiss);
        $firstBody = self::target($graph, $first, FlowEdgeKind::CaseMatch);
        $default = self::target($graph, $last, FlowEdgeKind::CaseMiss);
        $break = self::target($graph, $last, FlowEdgeKind::CaseMatch);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$firstBody]);
        self::assertInstanceOf(Stmt\EchoNode::class, $graph->vertices[$default]);
        self::assertNotSame($firstBody, $default);
        self::assertSame($default, self::target($graph, $firstBody, FlowEdgeKind::Next));
        self::assertSame($break, self::target($graph, $default, FlowEdgeKind::Next));
        self::assertInstanceOf(Stmt\BreakNode::class, $graph->vertices[$break]);
        $after = self::target($graph, $break, FlowEdgeKind::Break_);
        self::assertSame($graph->exit, self::target($graph, $after, FlowEdgeKind::Next));
    }

    #[Test]
    public function finallyReturnOverridesNormalContinuation(): void
    {
        $graph = self::graph('try { work(); } finally { return; } echo 1;');
        $work = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $normal = self::target($graph, $work, FlowEdgeKind::Next);
        $exceptional = self::target($graph, $work, FlowEdgeKind::Exception);
        self::assertNotSame($normal, $exceptional);
        foreach ([$normal, $exceptional] as $entry) {
            self::assertInstanceOf(Stmt\FinallyNode::class, $graph->vertices[$entry]);
            $return = self::target($graph, $entry, FlowEdgeKind::FinallyEnter);
            self::assertInstanceOf(Stmt\ReturnNode::class, $graph->vertices[$return]);
            self::assertSame([['to' => $graph->exit, 'kind' => FlowEdgeKind::Return_]], $graph->successors($return));
        }
    }

    #[Test]
    public function loopTransfersRunFinallyBeforeDistinctDestinations(): void
    {
        $graph = self::graph('while ($flag) { try { if ($stop) { break; } continue; } finally { cleanup(); } } echo 1;');
        $condition = self::target($graph, $graph->entry, FlowEdgeKind::Next);
        $branch = self::target($graph, $condition, FlowEdgeKind::TrueBranch);
        $after = self::target($graph, $condition, FlowEdgeKind::FalseBranch);
        $break = self::target($graph, $branch, FlowEdgeKind::TrueBranch);
        $continue = self::target($graph, $branch, FlowEdgeKind::FalseBranch);
        $breakFinally = self::target($graph, $break, FlowEdgeKind::Break_);
        $continueFinally = self::target($graph, $continue, FlowEdgeKind::Continue_);
        self::assertNotSame($breakFinally, $continueFinally);
        self::assertInstanceOf(Stmt\FinallyNode::class, $graph->vertices[$breakFinally]);
        self::assertInstanceOf(Stmt\FinallyNode::class, $graph->vertices[$continueFinally]);
        $breakCleanup = self::target($graph, $breakFinally, FlowEdgeKind::FinallyEnter);
        $continueCleanup = self::target($graph, $continueFinally, FlowEdgeKind::FinallyEnter);
        self::assertSame($after, self::target($graph, $breakCleanup, FlowEdgeKind::Next));
        self::assertSame($condition, self::target($graph, $continueCleanup, FlowEdgeKind::Next));
    }

    private static function graph(string $body): ControlFlowGraph
    {
        $result = (new PhpParser())->parse('<?php ' . $body, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors(), $body);
        self::assertInstanceOf(Stmt\BlockNode::class, $result->ast);
        $graph = ControlFlowBuilder::build($result->ast);
        self::assertNotNull($graph);
        foreach ($graph->edges as $from => $edges) {
            self::assertArrayHasKey($from, $graph->vertices);
            foreach ($edges as $edge) {
                self::assertArrayHasKey($edge['to'], $graph->vertices);
            }
        }

        return $graph;
    }

    private static function target(ControlFlowGraph $graph, int $from, FlowEdgeKind $kind): int
    {
        $targets = [];
        foreach ($graph->successors($from) as $edge) {
            if ($edge['kind'] === $kind) {
                $targets[] = $edge['to'];
            }
        }

        self::assertCount(1, $targets);

        return $targets[0];
    }
}
