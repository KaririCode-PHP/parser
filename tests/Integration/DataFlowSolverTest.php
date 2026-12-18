<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DataFlowSolverTest extends TestCase
{
    #[Test]
    public function diamondJoinsBothBranchesAndLeavesUnreachableVertexAbsent(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 4, vertices: array_fill(0, 6, null), edges: [
            0 => [self::edge(1, FlowEdgeKind::TrueBranch), self::edge(2, FlowEdgeKind::FalseBranch)],
            1 => [self::edge(3)],
            2 => [self::edge(3)],
            3 => [self::edge(4)],
            5 => [self::edge(4)],
        ]);

        $result = DataFlowSolver::solve(graph: $graph, domain: new FlowBitDomain(), initial: new FlowBits(0));
        self::assertNotNull($result);
        self::assertSame(1, $result[1]->bits);
        self::assertSame(2, $result[2]->bits);
        self::assertSame(3, $result[3]->bits);
        self::assertSame(3, $result[4]->bits);
        self::assertArrayNotHasKey(5, $result);
    }

    #[Test]
    public function backEdgeRevisitsHeaderUntilFixedPoint(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 3, vertices: array_fill(0, 4, null), edges: [
            0 => [self::edge(1)],
            1 => [self::edge(2, FlowEdgeKind::TrueBranch), self::edge(3, FlowEdgeKind::FalseBranch)],
            2 => [self::edge(1, FlowEdgeKind::Continue_)],
        ]);

        $result = DataFlowSolver::solve(graph: $graph, domain: new FlowBitDomain(), initial: new FlowBits(0));
        self::assertNotNull($result);
        self::assertSame(0, $result[0]->bits);
        self::assertSame(5, $result[1]->bits);
        self::assertSame(5, $result[2]->bits);
        self::assertSame(7, $result[3]->bits);
    }

    #[Test]
    public function infeasibleEdgesDoNotCreateStates(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 3, vertices: array_fill(0, 4, null), edges: [
            0 => [self::edge(1, FlowEdgeKind::TrueBranch), self::edge(2, FlowEdgeKind::FalseBranch)],
            1 => [self::edge(3)],
            2 => [self::edge(3)],
        ]);

        $result = DataFlowSolver::solve(graph: $graph, domain: new FlowBitDomain(pruneFalse: true), initial: new FlowBits(0));
        self::assertNotNull($result);
        self::assertArrayNotHasKey(2, $result);
        self::assertSame(1, $result[3]->bits);
    }

    #[Test]
    public function exceptionalEdgeReceivesItsOwnTransfer(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 3, vertices: array_fill(0, 4, null), edges: [
            0 => [self::edge(1), self::edge(2, FlowEdgeKind::Exception)],
            1 => [self::edge(3)],
            2 => [self::edge(3)],
        ]);
        $result = DataFlowSolver::solve(graph: $graph, domain: new FlowBitDomain(), initial: new FlowBits(0));
        self::assertNotNull($result);
        self::assertSame(0, $result[1]->bits);
        self::assertSame(8, $result[2]->bits);
        self::assertSame(8, $result[3]->bits);
    }

    #[Test]
    public function exactWorkLimitAndNoPartialResult(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [self::edge(1)]]);
        $domain = new FlowBitDomain();
        $initial = new FlowBits(0);
        foreach ([0, 1, 2] as $limit) {
            self::assertNull(DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial, options: new DataFlowOptions($limit)));
        }

        $result = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial, options: new DataFlowOptions(3));
        self::assertNotNull($result);
        self::assertCount(2, $result);
    }

    #[Test]
    public function invalidEndpointIsRejected(): void
    {
        $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null], edges: [0 => [self::edge(9)]]);
        self::assertNull(DataFlowSolver::solve(graph: $graph, domain: new FlowBitDomain(), initial: new FlowBits(0)));
    }

    /** @return array{to: int, kind: FlowEdgeKind} */
    private static function edge(int $to, FlowEdgeKind $kind = FlowEdgeKind::Next): array
    {
        return ['to' => $to, 'kind' => $kind];
    }
}

final readonly class FlowBits
{
    public function __construct(public int $bits) {}
}

/** @implements DataFlowDomain<FlowBits> */
final class FlowBitDomain implements DataFlowDomain
{
    public function __construct(private readonly bool $pruneFalse = false) {}

    #[\Override]
    public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
    {
        if ($this->pruneFalse && $edge === FlowEdgeKind::FalseBranch) {
            return null;
        }

        $bit = match ($edge) {
            FlowEdgeKind::TrueBranch => 1,
            FlowEdgeKind::FalseBranch => 2,
            FlowEdgeKind::Continue_ => 4,
            FlowEdgeKind::Exception => 8,
            default => 0,
        };

        return new FlowBits($input->bits | $bit);
    }

    #[\Override]
    public function join(object $left, object $right): object
    {
        return new FlowBits($left->bits | $right->bits);
    }

    #[\Override]
    public function equivalent(object $left, object $right): bool
    {
        return $left->bits === $right->bits;
    }
}
