<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ControlFlowGraphTest extends TestCase
{
    #[Test]
    public function emptyBlockConnectsEntryToExit(): void
    {
        $graph = self::graph('');
        self::assertSame([null, null], $graph->vertices);
        self::assertSame([['to' => $graph->exit, 'kind' => FlowEdgeKind::Next]], $graph->successors($graph->entry));
        self::assertSame([], $graph->successors($graph->exit));
        self::assertSame([$graph->entry, $graph->exit], $graph->reachable());
    }

    #[Test]
    public function ifElseIfAndElseConvergeAtTheFollowingStatement(): void
    {
        $graph = self::graph("if (\$a) {\n echo 1;\n} elseif (\$b) {\n echo 2;\n} else {\n echo 3;\n}\necho 4;");
        $first = self::atLine($graph, 2);
        $second = self::atLine($graph, 4);
        $join = self::atLine($graph, 9);

        self::assertEdge(graph: $graph, from: $graph->entry, to: $first, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $first, to: self::atLine($graph, 3), kind: FlowEdgeKind::TrueBranch);
        self::assertEdge(graph: $graph, from: $first, to: $second, kind: FlowEdgeKind::FalseBranch);
        self::assertEdge(graph: $graph, from: $second, to: self::atLine($graph, 5), kind: FlowEdgeKind::TrueBranch);
        self::assertEdge(graph: $graph, from: $second, to: self::atLine($graph, 7), kind: FlowEdgeKind::FalseBranch);

        foreach ([3, 5, 7] as $line) {
            self::assertEdge(graph: $graph, from: self::atLine($graph, $line), to: $join, kind: FlowEdgeKind::Next);
        }

        self::assertEdge(graph: $graph, from: $join, to: $graph->exit, kind: FlowEdgeKind::Next);
        self::assertCount(count($graph->vertices), $graph->reachable());
    }

    #[Test]
    public function whileContinueAndBreakHaveDistinctTargets(): void
    {
        $graph = self::graph("while (\$a) {\n if (\$b) {\n continue;\n }\n break;\n}\necho 1;");
        $header = self::atLine($graph, 2);
        $after = self::atLine($graph, 8);
        self::assertEdge(graph: $graph, from: $graph->entry, to: $header, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $header, to: $after, kind: FlowEdgeKind::FalseBranch);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 4), to: $header, kind: FlowEdgeKind::Continue_);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 6), to: $after, kind: FlowEdgeKind::Break_);
    }

    #[Test]
    public function doWhileEntersBodyBeforeCondition(): void
    {
        $graph = self::graph("do {\n echo 1;\n} while (\$a);\necho 2;");
        $body = self::atLine($graph, 3);
        $condition = self::atLine($graph, 4);
        self::assertEdge(graph: $graph, from: $graph->entry, to: $body, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $body, to: $condition, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $condition, to: $body, kind: FlowEdgeKind::TrueBranch);
        self::assertEdge(graph: $graph, from: $condition, to: self::atLine($graph, 5), kind: FlowEdgeKind::FalseBranch);
    }

    #[Test]
    public function forContinueExecutesUpdateBeforeCondition(): void
    {
        $graph = self::graph("for (\n \$i = 0;\n \$i < 3;\n ++\$i\n) {\n continue;\n}\necho 1;");
        $init = self::atLine($graph, 3);
        $condition = self::atLine($graph, 4);
        $step = self::atLine($graph, 5);
        $continue = self::atLine($graph, 7);
        self::assertEdge(graph: $graph, from: $graph->entry, to: $init, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $init, to: $condition, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $condition, to: $continue, kind: FlowEdgeKind::TrueBranch);
        self::assertEdge(graph: $graph, from: $continue, to: $step, kind: FlowEdgeKind::Continue_);
        self::assertEdge(graph: $graph, from: $step, to: $condition, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $condition, to: self::atLine($graph, 9), kind: FlowEdgeKind::FalseBranch);
    }

    #[Test]
    public function unconditionalForHasNoNormalExitWithoutBreak(): void
    {
        $graph = self::graph("for (;;) {\n continue;\n}\necho 1;");
        self::assertNotContains($graph->exit, $graph->reachable());
        self::assertNotContains(self::atLine($graph, 5), $graph->reachable());
    }

    #[Test]
    public function foreachEvaluatesIterableOnceAndContinuesAtIteration(): void
    {
        $graph = self::graph("foreach (\n \$items as \$key => \$value\n) {\n continue;\n}\necho 1;");
        $iteration = self::atLine($graph, 2);
        $iterable = self::atLine($graph, 3);
        $body = self::atLine($graph, 5);
        $after = self::atLine($graph, 7);

        self::assertEdge(graph: $graph, from: $graph->entry, to: $iterable, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $iterable, to: $iteration, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $iteration, to: $body, kind: FlowEdgeKind::Iterate);
        self::assertEdge(graph: $graph, from: $iteration, to: $after, kind: FlowEdgeKind::Exhausted);
        self::assertEdge(graph: $graph, from: $body, to: $iteration, kind: FlowEdgeKind::Continue_);
    }

    #[Test]
    public function switchDefaultInMiddleAndFallthroughDoNotRetestCases(): void
    {
        $graph = self::graph("switch (\$x) {\n case 1:\n echo 1;\n default:\n echo 2;\n case 3:\n echo 3;\n break;\n}\necho 4;");
        $first = self::atLine($graph, 3);
        $last = self::atLine($graph, 7);
        $default = self::atLine($graph, 6);
        $after = self::atLine($graph, 11);

        self::assertEdge(graph: $graph, from: self::atLine($graph, 2), to: $first, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $first, to: self::atLine($graph, 4), kind: FlowEdgeKind::CaseMatch);
        self::assertEdge(graph: $graph, from: $first, to: $last, kind: FlowEdgeKind::CaseMiss);
        self::assertEdge(graph: $graph, from: $last, to: $default, kind: FlowEdgeKind::CaseMiss);
        self::assertEdge(graph: $graph, from: $last, to: self::atLine($graph, 8), kind: FlowEdgeKind::CaseMatch);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 4), to: $default, kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: $default, to: self::atLine($graph, 8), kind: FlowEdgeKind::Next);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 9), to: $after, kind: FlowEdgeKind::Break_);
    }

    #[Test]
    public function switchWithoutDefaultCanSkipAllCases(): void
    {
        $graph = self::graph("switch (\$x) {\n case 1:\n echo 1;\n}\necho 2;");
        self::assertEdge(graph: $graph, from: self::atLine($graph, 3), to: self::atLine($graph, 6), kind: FlowEdgeKind::CaseMiss);
    }

    #[Test]
    public function nestedBreakAndContinueUseTheCorrectEnclosingLevel(): void
    {
        $graph = self::graph("while (\$outer) {\n while (\$inner) {\n if (\$stop) {\n break 2;\n }\n continue 2;\n }\n}\necho 1;");
        self::assertEdge(graph: $graph, from: self::atLine($graph, 5), to: self::atLine($graph, 10), kind: FlowEdgeKind::Break_);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 7), to: self::atLine($graph, 2), kind: FlowEdgeKind::Continue_);
    }

    #[Test]
    public function switchCountsAsALevelForContinue(): void
    {
        $graph = self::graph("while (\$outer) {\n switch (\$x) {\n case 1:\n continue;\n case 2:\n continue 2;\n }\n echo 1;\n}");
        self::assertEdge(graph: $graph, from: self::atLine($graph, 5), to: self::atLine($graph, 9), kind: FlowEdgeKind::Continue_);
        self::assertEdge(graph: $graph, from: self::atLine($graph, 7), to: self::atLine($graph, 2), kind: FlowEdgeKind::Continue_);
    }

    #[Test]
    public function explicitLevelOneMatchesImplicitTransfer(): void
    {
        $graph = self::graph("while (\$a) {\n continue 1;\n}");
        self::assertEdge(graph: $graph, from: self::atLine($graph, 3), to: self::atLine($graph, 2), kind: FlowEdgeKind::Continue_);
    }

    /** @return array<string, array{string, FlowEdgeKind}> */
    public static function terminatingStatements(): array
    {
        return [
            'return' => ['return 1;', FlowEdgeKind::Return_],
            'throw' => ['throw new \Exception();', FlowEdgeKind::Throw_],
            'exit' => ['exit(1);', FlowEdgeKind::Exit_],
        ];
    }

    #[DataProvider('terminatingStatements')]
    #[Test]
    public function abruptTransferDoesNotReachFollowingStatement(string $statement, FlowEdgeKind $kind): void
    {
        $graph = self::graph($statement . "\necho 2;");
        $terminal = self::atLine($graph, 2);
        self::assertSame([['to' => $graph->exit, 'kind' => $kind]], $graph->successors($terminal));
        self::assertNotContains(self::atLine($graph, 3), $graph->reachable());
    }

    /** @return list<array{string}> */
    public static function unsupportedStatements(): array
    {
        return [
            ['goto done; done: echo 1;'],
            ['while ($a) { continue 2; }'],
            ['while ($a) { break 0; }'],
            ['declare(ticks=1) {}'],
            ['function nested() {}'],
        ];
    }

    #[DataProvider('unsupportedStatements')]
    #[Test]
    public function unsupportedControlReturnsNoGraph(string $body): void
    {
        self::assertNull(ControlFlowBuilder::build(self::parse($body)));
    }

    private static function parse(string $body): BlockNode
    {
        $result = (new PhpParser())->parse("<?php\n" . $body);
        self::assertFalse($result->hasErrors(), $body);
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }

    private static function graph(string $body): ControlFlowGraph
    {
        $graph = ControlFlowBuilder::build(self::parse($body));
        self::assertNotNull($graph);
        foreach ($graph->edges as $from => $edges) {
            self::assertArrayHasKey($from, $graph->vertices);
            foreach ($edges as $edge) {
                self::assertArrayHasKey($edge['to'], $graph->vertices);
            }
        }

        return $graph;
    }

    private static function atLine(ControlFlowGraph $graph, int $line): int
    {
        foreach ($graph->vertices as $id => $node) {
            if ($node !== null && $node->span()->start->line === $line) {
                return $id;
            }
        }

        self::fail('No graph vertex on line ' . $line);
    }

    private static function assertEdge(ControlFlowGraph $graph, int $from, int $to, FlowEdgeKind $kind): void
    {
        self::assertContains(['to' => $to, 'kind' => $kind], $graph->successors($from));
    }
}
