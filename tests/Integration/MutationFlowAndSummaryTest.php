<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\FunctionSummaryJoin;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationFlowAndSummaryTest extends TestCase
{
    /** @return iterable<string, array{FlowEdgeKind, bool}> */
    public static function edgeCases(): iterable
    {
        foreach ([FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch, FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted, FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss] as $edge) {
            yield $edge->name => [$edge, true];
        }

        foreach ([FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss, FlowEdgeKind::Break_, FlowEdgeKind::Continue_, FlowEdgeKind::Next] as $edge) {
            yield $edge->name => [$edge, false];
        }
    }

    #[DataProvider('edgeCases')]
    #[Test]
    public function typeTransferClassifiesEveryRelevantEdge(FlowEdgeKind $edge, bool $quarantined): void
    {
        $state = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $result = (new PhpTypeTransfer())->transfer(node: new VariableNode('$x', Span::zero()), input: $state, edge: $edge);
        self::assertInstanceOf(TypeEnvironment::class, $result);
        self::assertSame($quarantined, $result->isQuarantined());
    }

    #[Test]
    public function solverChargesVertexAndEdgeSeparatelyAndRejectsInvalidEndpoints(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [['to' => 1, 'kind' => FlowEdgeKind::Next]]]);
        $domain = new PhpTypeTransfer();
        $state = TypeEnvironment::empty();

        foreach ([0, 1, 2] as $budget) {
            self::assertNull(DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state, options: new DataFlowOptions($budget)));
        }

        $result = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state, options: new DataFlowOptions(3));
        self::assertNotNull($result);
        self::assertSame([0, 1], array_keys($result));
        $invalid = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [['to' => 2, 'kind' => FlowEdgeKind::Next]]]);
        self::assertNull(DataFlowSolver::solve(graph: $invalid, domain: $domain, initial: $state));
        $invalid = new ControlFlowGraph(entry: 0, exit: 2, vertices: [null, null], edges: []);
        self::assertNull(DataFlowSolver::solve(graph: $invalid, domain: $domain, initial: $state));
    }

    #[Test]
    public function summaryJoinRetainsPossibleThrowsAndRejectsIncompatibleContracts(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $bool = AbstractType::of(Kind::True_, Kind::False_);
        $plain = new FunctionParameterEffect($int);
        $a = new FunctionEffectSummary(parameters: [$plain], returnType: $int, mayThrow: false);
        $b = new FunctionEffectSummary(parameters: [$plain], returnType: $bool, mayThrow: true);
        $joined = FunctionSummaryJoin::merge($a, $b);
        self::assertNotNull($joined);
        self::assertTrue($joined->mayThrow);
        self::assertTrue($joined->returnType->equivalent($int->join($bool)));
        $joined = FunctionSummaryJoin::merge($b, $a);
        self::assertNotNull($joined);
        self::assertTrue($joined->mayThrow);
        $different = new FunctionEffectSummary([new FunctionParameterEffect($bool)], $int);
        self::assertNull(FunctionSummaryJoin::merge($a, $different));
        $exposes = new FunctionEffectSummary([new FunctionParameterEffect(accepted: $int, exposes: true)], $int);
        self::assertNull(FunctionSummaryJoin::merge($a, $exposes));
        $writes = new FunctionEffectSummary([new FunctionParameterEffect($int, $bool)], $int);
        self::assertNull(FunctionSummaryJoin::merge($a, $writes));
        self::assertNull(FunctionSummaryJoin::merge($writes, $a));
        $joined = FunctionSummaryJoin::merge($writes, new FunctionEffectSummary([new FunctionParameterEffect($int, $int)], $int));
        self::assertNotNull($joined);
        self::assertNotNull($joined->parameters[0]->replacement);
        self::assertTrue($joined->parameters[0]->replacement->equivalent($int->join($bool)));
    }
}
