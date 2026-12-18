<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\FinallyNode;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionalControlFlowTest extends TestCase
{
    #[Test]
    public function catchSelectionIsOrderedAndCatchFailureEscapes(): void
    {
        $graph = self::graph("try {\n throw new E();\n} catch (A \$e) {\n throw new F();\n} catch (B \$e) {\n echo 2;\n}\necho 3;");
        $first = self::atLine($graph, 4);
        $second = self::atLine($graph, 6);
        $throw = self::atLine($graph, 3);
        self::assertSame($first, self::target(graph: $graph, from: $throw, kind: FlowEdgeKind::Throw_));
        self::assertSame($second, self::target(graph: $graph, from: $first, kind: FlowEdgeKind::CatchMiss));
        self::assertSame($graph->exit, self::target(graph: $graph, from: $second, kind: FlowEdgeKind::CatchMiss));
        $catchThrow = self::target(graph: $graph, from: $first, kind: FlowEdgeKind::CatchMatch);
        self::assertSame(self::atLine($graph, 5), $catchThrow);
        self::assertSame($graph->exit, self::target(graph: $graph, from: $catchThrow, kind: FlowEdgeKind::Throw_));
        $body = self::target(graph: $graph, from: $second, kind: FlowEdgeKind::CatchMatch);
        self::assertSame(self::atLine($graph, 9), self::target(graph: $graph, from: $body, kind: FlowEdgeKind::Next));
    }

    #[Test]
    public function implicitExceptionFromConditionEntersHandler(): void
    {
        $graph = self::graph("try {\n if (check()) {\n echo 1;\n }\n} catch (E \$e) {\n echo 2;\n}");
        $condition = self::atLine($graph, 3);
        self::assertSame(self::atLine($graph, 6), self::target(graph: $graph, from: $condition, kind: FlowEdgeKind::Exception));
        self::assertSame(self::atLine($graph, 4), self::target(graph: $graph, from: $condition, kind: FlowEdgeKind::TrueBranch));
    }

    #[Test]
    public function normalAndReturnContinuationsHaveSeparateFinallyCopies(): void
    {
        $graph = self::graph("try {\n if (\$flag) {\n return 1;\n }\n echo 2;\n} finally {\n echo 3;\n}\necho 4;");
        $return = self::target(graph: $graph, from: self::atLine($graph, 4), kind: FlowEdgeKind::Return_);
        $normal = self::target(graph: $graph, from: self::atLine($graph, 6), kind: FlowEdgeKind::Next);
        self::assertNotSame($normal, $return);
        self::assertSame($graph->exit, self::resume($graph, $return));
        self::assertSame(self::atLine($graph, 10), self::resume($graph, $normal));
    }

    #[Test]
    public function breakAndContinuePassThroughFinally(): void
    {
        $graph = self::graph("while (\$flag) {\n try {\n if (\$stop) {\n break;\n }\n continue;\n } finally {\n echo 1;\n }\n}\necho 2;");
        $break = self::target(graph: $graph, from: self::atLine($graph, 5), kind: FlowEdgeKind::Break_);
        $continue = self::target(graph: $graph, from: self::atLine($graph, 7), kind: FlowEdgeKind::Continue_);
        self::assertNotSame($break, $continue);
        self::assertSame(self::atLine($graph, 12), self::resume($graph, $break));
        self::assertSame(self::atLine($graph, 2), self::resume($graph, $continue));
    }

    #[Test]
    public function returnInsideFinallyOverridesPendingNormalContinuation(): void
    {
        $graph = self::graph("try {\n echo 1;\n} finally {\n return 2;\n}\necho 3;");
        $entry = self::target(graph: $graph, from: self::atLine($graph, 3), kind: FlowEdgeKind::Next);
        $body = self::target(graph: $graph, from: $entry, kind: FlowEdgeKind::FinallyEnter);
        self::assertSame($graph->exit, self::target(graph: $graph, from: $body, kind: FlowEdgeKind::Return_));
        self::assertNotContains(self::atLine($graph, 7), $graph->reachable());
    }

    #[Test]
    public function directExitBypassesFinallyOnItsExitEdge(): void
    {
        $graph = self::graph("try {\n exit(1);\n} finally {\n echo 2;\n}");
        self::assertSame($graph->exit, self::target(graph: $graph, from: self::atLine($graph, 3), kind: FlowEdgeKind::Exit_));
    }

    #[Test]
    public function nestedFinallyResumesOuterCleanupBeforeExit(): void
    {
        $graph = self::graph("try {\n try {\n return 1;\n } finally {\n echo 2;\n }\n} finally {\n echo 3;\n}\necho 4;");
        $inner = self::target(graph: $graph, from: self::atLine($graph, 4), kind: FlowEdgeKind::Return_);
        $outer = self::resume($graph, $inner);
        self::assertNotSame($inner, $outer);
        self::assertSame($graph->exit, self::resume($graph, $outer));
        self::assertNotContains(self::atLine($graph, 11), $graph->reachable());
    }

    #[Test]
    public function catchMissRunsFinallyBeforePropagatingToOuterCatch(): void
    {
        $graph = self::graph("try {\n try {\n throw new E();\n } catch (A \$e) {\n echo 1;\n } finally {\n echo 2;\n }\n} catch (B \$e) {\n echo 3;\n}");
        $handler = self::atLine($graph, 5);
        $finally = self::target(graph: $graph, from: $handler, kind: FlowEdgeKind::CatchMiss);
        self::assertSame(self::atLine($graph, 10), self::resume($graph, $finally));
    }

    private static function graph(string $body): ControlFlowGraph
    {
        $result = (new PhpParser())->parse("<?php\n" . $body);
        self::assertFalse($result->hasErrors(), $body);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $graph = ControlFlowBuilder::build($result->ast);
        self::assertNotNull($graph);

        return $graph;
    }

    private static function atLine(ControlFlowGraph $graph, int $line): int
    {
        foreach ($graph->vertices as $id => $node) {
            if ($node !== null && $node->span()->start->line === $line) {
                return $id;
            }
        }

        self::fail('No vertex at line ' . $line);
    }

    private static function target(ControlFlowGraph $graph, int $from, FlowEdgeKind $kind): int
    {
        $edges = array_values(array_filter($graph->successors($from), static fn(array $edge): bool => $edge['kind'] === $kind));
        self::assertCount(1, $edges);

        return $edges[0]['to'];
    }

    private static function resume(ControlFlowGraph $graph, int $entry): int
    {
        self::assertInstanceOf(FinallyNode::class, $graph->vertices[$entry]);
        $body = self::target(graph: $graph, from: $entry, kind: FlowEdgeKind::FinallyEnter);

        return self::target(graph: $graph, from: $body, kind: FlowEdgeKind::Next);
    }
}
