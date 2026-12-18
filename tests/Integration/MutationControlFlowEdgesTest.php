<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\AST\Stmt\FinallyNode;
use KaririCode\Parser\Core\AST\Stmt\TryCatchNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Edges of ControlFlowBuilder that escaped mutants of the full gate showed
 * untested: the exact work and vertex limits (20,000 each), which vertices
 * of a try region may throw, and the loop targets a finally keeps.
 */
final class MutationControlFlowEdgesTest extends TestCase
{
    /**
     * Every statement visited, switch case and finally copy costs a unit of
     * work; the 20,000th is allowed, the next one is not, whichever step
     * takes it. Empty blocks cost work and add no vertex.
     *
     * @return array<string, array{string, bool}>
     */
    public static function workLimits(): array
    {
        return [
            // A branch statement is not read by a sequence, which would also count it.
            'a branch takes the last unit' => ['if ($a) $b; ' . str_repeat('{}', 19997), true],
            'a branch takes one unit too many' => ['if ($a) $b; ' . str_repeat('{}', 19998), false],
            'cases take the last unit' => ['switch ($x) { ' . str_repeat('case 1: ', 19997) . 'default: }', true],
            'cases and their statements take too many' => ['switch ($x) { ' . str_repeat('case 1: ' . str_repeat('{}', 9) . ' ', 2000) . '}', false],
            'finally copies take the last unit' => [str_repeat('try {} finally {} ', 3333), true],
            'finally copies take too many' => [str_repeat('try {} finally {} ', 3400), false],
        ];
    }

    #[DataProvider('workLimits')]
    #[Test]
    public function theWorkLimitIsExact(string $source, bool $supported): void
    {
        self::assertSame($supported, self::build($source)[0] !== null);
    }

    #[Test]
    public function theVertexLimitIsExact(): void
    {
        self::assertCount(20000, self::build(str_repeat('$a; ', 19998))[0]->vertices ?? []);
        self::assertNull(self::build(str_repeat('$a; ', 19999))[0]);
        // A for loop's expressions are counted before any of them is read.
        self::assertCount(20000, self::build('for (' . implode(', ', array_fill(0, 19997, '$a')) . ';;) {}')[0]->vertices ?? []);
        self::assertNull(self::build('for (' . implode(', ', array_fill(0, 19998, '$a')) . ';;) {}')[0]);
    }

    #[Test]
    public function aSequenceLongerThanTheWorkLeftIsRejectedBeforeItsStatementsAreRead(): void
    {
        self::assertSame([null, 1], self::build(str_repeat('$a; ', 20000)));
    }

    #[Test]
    public function theBudgetIsPolledAtEachStepOfASwitch(): void
    {
        // The block, the switch, each case, each test and the discriminant.
        self::assertSame(7, self::build('switch ($x) { case 1: case 2: }')[1]);
    }

    #[Test]
    public function aFinallyCopyThatRunsOutOfWorkHasBeenEntered(): void
    {
        // The copy's unit of work is the 20,000th: its body exceeds the
        // limit after polling, and its entry vertex is polled before the
        // build gives up.
        self::assertSame([null, 20002], self::build('try {} finally {} ' . str_repeat('{}', 19997)));
    }

    #[Test]
    public function catchAndFinallyBodiesThrowToTheEnclosingHandler(): void
    {
        $graph = self::graph("try {\n a();\n} catch (E \$e) {\n b();\n}");
        self::assertSame([$graph->exit], self::targets($graph, self::atLine($graph, 5), FlowEdgeKind::Exception));

        $graph = self::graph("try {\n a();\n} catch (E \$e) {\n b();\n} finally {\n c();\n}");
        $handlers = self::targets($graph, self::atLine($graph, 5), FlowEdgeKind::Exception);
        self::assertCount(1, $handlers);
        self::assertInstanceOf(FinallyNode::class, $graph->vertices[$handlers[0]]);

        $graph = self::graph("try {\n a();\n} finally {\n c();\n}");
        foreach (self::allAtLine($graph, 5) as $copy) {
            self::assertSame([$graph->exit], self::targets($graph, $copy, FlowEdgeKind::Exception));
        }
    }

    #[Test]
    public function handlerEntriesDoNotThrow(): void
    {
        $graph = self::graph("try {\n try {\n a();\n } catch (A \$x) {\n } finally {\n }\n} catch (E \$e) {\n}");
        foreach ($graph->vertices as $id => $node) {
            if ($node instanceof CatchNode || $node instanceof FinallyNode) {
                self::assertSame([], self::targets($graph, $id, FlowEdgeKind::Exception), $node::class);
            }
        }
    }

    #[Test]
    public function aStatementAfterATryIsBackInTheEnclosingRegion(): void
    {
        $graph = self::graph("f();\ntry {\n g();\n} catch (E \$e) {\n}");
        self::assertSame([], self::targets($graph, self::atLine($graph, 2), FlowEdgeKind::Exception));
    }

    #[Test]
    public function jumpsAndEmptyConditionsInATryDoNotThrow(): void
    {
        $graph = self::graph("try {\n for (;;) {\n break;\n }\n while (\$a) {\n continue;\n }\n ?>x<?php\n} catch (E \$e) {\n}");
        $quiet = 0;
        foreach ($graph->vertices as $id => $node) {
            if ($id > 1 && ($node === null || \in_array($node::class, [\KaririCode\Parser\Core\AST\Stmt\BreakNode::class, \KaririCode\Parser\Core\AST\Stmt\ContinueNode::class, \KaririCode\Parser\Core\AST\Stmt\InlineHtmlNode::class], true))) {
                self::assertSame([], self::targets($graph, $id, FlowEdgeKind::Exception), $node === null ? 'empty condition' : $node::class);
                ++$quiet;
            }
        }
        self::assertSame(4, $quiet);
    }

    #[Test]
    public function aFinallyKeepsTheTargetsOfEveryEnclosingLoop(): void
    {
        $graph = self::graph("while (\$a) {\n while (\$b) {\n try {\n break 2;\n } finally {\n }\n }\n}\necho 1;");
        $break = self::targets($graph, self::atLine($graph, 5), FlowEdgeKind::Break_);
        self::assertCount(1, $break);
        // The finally body is empty: entering it resumes after the outer loop.
        self::assertSame([self::atLine($graph, 10)], self::targets($graph, $break[0], FlowEdgeKind::FinallyEnter));
    }

    #[Test]
    public function aFinallyThatIsNoFinallyNodeIsUnsupported(): void
    {
        $empty = new BlockNode([], Span::zero());
        $try = new TryCatchNode($empty, [], new BlockNode([], Span::zero()), Span::zero());

        self::assertNull(ControlFlowBuilder::build(new BlockNode([$try], Span::zero())));
    }

    /** @return array{?ControlFlowGraph, int} the graph and the polls of its build */
    private static function build(string $body): array
    {
        $ast = (new PhpParser())->parse('<?php ' . $body)->ast;
        self::assertInstanceOf(BlockNode::class, $ast);
        $polls = 0;
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$polls): bool {
            ++$polls;

            return false;
        }), new DiagnosticBag());

        return [ControlFlowBuilder::build($ast, $budget), $polls];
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
        $ids = self::allAtLine($graph, $line);
        self::assertNotSame([], $ids, 'No vertex at line ' . $line);

        return $ids[0];
    }

    /** @return list<int> */
    private static function allAtLine(ControlFlowGraph $graph, int $line): array
    {
        $ids = [];
        foreach ($graph->vertices as $id => $node) {
            if ($node !== null && $node->span()->start->line === $line) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<int> */
    private static function targets(ControlFlowGraph $graph, int $from, FlowEdgeKind $kind): array
    {
        return array_values(array_map(
            static fn(array $edge): int => $edge['to'],
            array_filter($graph->successors($from), static fn(array $edge): bool => $edge['kind'] === $kind),
        ));
    }
}
