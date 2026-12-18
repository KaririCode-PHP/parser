<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\CallGraphBuilder;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\FunctionSummaryJoin;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationFlowAndSummaryContractsTest extends TestCase
{
    #[Test]
    public function unknownEdgesQuarantineAndControlEdgesPreserveFacts(): void
    {
        $domain = new PhpTypeTransfer();
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $unknown = [FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch, FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted, FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss];

        foreach ($unknown as $edge) {
            $state = $domain->transfer(node: null, input: $input, edge: $edge);
            self::assertInstanceOf(TypeEnvironment::class, $state);
            self::assertTrue($state->isQuarantined(), $edge->name);
        }

        $node = new VariableNode('$x', Span::zero());
        foreach ([FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss, FlowEdgeKind::Break_, FlowEdgeKind::Continue_] as $edge) {
            $state = $domain->transfer(node: $node, input: $input, edge: $edge);
            self::assertSame($input, $state, $edge->name);
        }
    }

    #[Test]
    public function solverExactBudgetAndInvalidEndpointsNeverReturnPartialFacts(): void
    {
        $domain = new PhpTypeTransfer();
        $state = TypeEnvironment::empty();
        $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]]]);

        for ($steps = 0; $steps < 3; ++$steps) {
            self::assertNull(DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state, options: new DataFlowOptions(maxSteps: $steps)));
        }

        $facts = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state, options: new DataFlowOptions(maxSteps: 3));
        self::assertNotNull($facts);
        self::assertSame([0, 1], array_keys($facts));
        foreach ([
            new ControlFlowGraph(entry: 2, exit: 1, vertices: [null, null], edges: []),
            new ControlFlowGraph(entry: 0, exit: 2, vertices: [null, null], edges: []),
            new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [['to' => 2, 'kind' => FlowEdgeKind::Next]]]),
        ] as $invalid) {
            self::assertNull(DataFlowSolver::solve(graph: $invalid, domain: $domain, initial: $state));
        }
    }

    #[Test]
    public function summaryJoinPreservesExceptionalPossibility(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $left = new FunctionEffectSummary(parameters: [], returnType: $int, mayThrow: false);
        $right = new FunctionEffectSummary(parameters: [], returnType: $int, mayThrow: true);
        $joined = FunctionSummaryJoin::merge($left, $right);
        self::assertNotNull($joined);
        self::assertTrue($joined->mayThrow);
        $joined = FunctionSummaryJoin::merge($right, $left);
        self::assertNotNull($joined);
        self::assertTrue($joined->mayThrow);
    }

    #[Test]
    public function summaryJoinRejectsDifferentAcceptanceExposureAndConditionalReplacement(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $bool = AbstractType::of(Kind::True_, Kind::False_);
        $ordinary = new FunctionEffectSummary([new FunctionParameterEffect($int)], $bool);
        foreach ([
            new FunctionParameterEffect($bool),
            new FunctionParameterEffect(accepted: $int, exposes: true),
            new FunctionParameterEffect(accepted: $int, replacement: $bool),
        ] as $parameter) {
            $different = new FunctionEffectSummary([$parameter], $bool);
            self::assertNull(FunctionSummaryJoin::merge($ordinary, $different));
            self::assertNull(FunctionSummaryJoin::merge($different, $ordinary));
        }
    }

    #[Test]
    public function graphSiteBudgetAcceptsExactBoundaryAndRejectsOverflow(): void
    {
        $source = 'function f() {' . str_repeat('\f();', 1024) . '}';
        $function = self::function($source);
        $graph = CallGraphBuilder::build(['f' => $function]);
        self::assertNotNull($graph);
        self::assertCount(1024, $graph->sites['f']);
        self::assertSame(['f'], $graph->calleesOf('f'));
        self::assertNull(CallGraphBuilder::build(['wrong' => $function]));
        self::assertNull(CallGraphBuilder::build(['f' => self::function('function f() {' . str_repeat('\f();', 1025) . '}')]));
    }

    private static function function(string $source): FunctionNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors());
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $node = $parsed->ast->statements()[0];
        self::assertInstanceOf(FunctionNode::class, $node);

        return $node;
    }
}
