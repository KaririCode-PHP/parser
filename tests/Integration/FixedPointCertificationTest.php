<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FixedPointCertificationTest extends TestCase
{
    #[Test]
    public function cyclicGraphsConvergeWithoutPublishingPartialFacts(): void
    {
        $next = FlowEdgeKind::Next;
        $initial = HeapFlowState::empty()->assign('$x', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $domain = new PhpHeapTransfer('certification');

        foreach ([2, 8, 32, 128] as $size) {
            $edges = [];
            for ($vertex = 0; $vertex < $size; ++$vertex) {
                $edges[$vertex] = [
                    ['to' => $vertex, 'kind' => $next],
                    ['to' => ($vertex + 1) % $size, 'kind' => $next],
                    ['to' => ($vertex + $size - 1) % $size, 'kind' => $next],
                ];
            }
            $graph = new ControlFlowGraph(0, $size - 1, array_fill(0, $size + 1, null), $edges);
            self::assertNull(DataFlowSolver::solve($graph, $domain, $initial, new DataFlowOptions(maxSteps: 4 * $size - 1)));
            $states = DataFlowSolver::solve($graph, $domain, $initial, new DataFlowOptions(maxSteps: 4 * $size));
            self::assertNotNull($states);
            self::assertCount($size, $states);
            self::assertArrayNotHasKey($size, $states);
            foreach ($states as $state) {
                self::assertTrue($initial->equivalent($state));
            }
        }
    }

    #[Test]
    public function invalidEndpointsAndEdgesFailClosed(): void
    {
        $initial = HeapFlowState::empty();
        $domain = new PhpHeapTransfer('certification');
        $badEndpoint = new ControlFlowGraph(0, 2, [null, null], []);
        self::assertNull(DataFlowSolver::solve($badEndpoint, $domain, $initial));
        $badEdge = new ControlFlowGraph(0, 1, [null, null], [
            0 => [['to' => 2, 'kind' => FlowEdgeKind::Next]],
        ]);
        self::assertNull(DataFlowSolver::solve($badEdge, $domain, $initial));
    }
}
