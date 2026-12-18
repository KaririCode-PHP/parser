<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticOptimizationContractsTest extends TestCase
{
    #[Test]
    public function reachabilityPreservesDepthFirstOrderWithCyclesAndDuplicateEdges(): void
    {
        $next = FlowEdgeKind::Next;
        $graph = new ControlFlowGraph(0, 4, array_fill(0, 6, null), [
            0 => [['to' => 1, 'kind' => $next], ['to' => 2, 'kind' => $next]],
            2 => [['to' => 0, 'kind' => $next], ['to' => 3, 'kind' => $next]],
            3 => [['to' => 1, 'kind' => $next], ['to' => 2, 'kind' => $next]],
            1 => [['to' => 3, 'kind' => $next], ['to' => 4, 'kind' => $next]],
        ]);
        self::assertSame([0, 2, 3, 1, 4], $graph->reachable());
        $initial = HeapFlowState::empty();
        $domain = new PhpHeapTransfer('optimization-contract');
        $states = DataFlowSolver::solve($graph, $domain, $initial);
        self::assertNotNull($states);
        self::assertCount(5, $states);
        self::assertArrayNotHasKey(5, $states);
        foreach ($states as $state) {
            self::assertTrue($initial->equivalent($state));
        }
        self::assertNull(DataFlowSolver::solve($graph, $domain, $initial, new DataFlowOptions(maxSteps: 1)));
    }

    #[Test]
    public function identityFastPathsDoNotReplaceStructuralEquivalence(): void
    {
        $integer = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        $points = PointsToSet::nonHeap();
        $cell = new HeapCell($integer, $points);
        $equal = new HeapCell($integer, $points);
        $different = new HeapCell($string, $points);
        self::assertTrue($cell->equivalent($cell));
        self::assertTrue($cell->equivalent($equal));
        self::assertFalse($cell->equivalent($different));
        $snapshot = ArraySnapshot::empty()->write('x', $cell);
        $same = ArraySnapshot::empty()->write('x', $equal);
        $other = ArraySnapshot::empty()->write('x', $different);
        self::assertNotNull($snapshot);
        self::assertNotNull($same);
        self::assertNotNull($other);
        self::assertTrue($snapshot->equivalent($snapshot));
        self::assertTrue($snapshot->equivalent($same));
        self::assertFalse($snapshot->equivalent($other));
        $types = TypeEnvironment::empty()->assign('$x', $integer);
        self::assertTrue($types->equivalent($types));
        self::assertTrue($types->equivalent(TypeEnvironment::empty()->assign('$x', $integer)));
        self::assertFalse($types->equivalent($types->assign('$x', $string)));
        $heap = HeapFlowState::empty()->assign('$x', $integer, $points);
        self::assertTrue($heap->equivalent($heap));
        self::assertTrue($heap->equivalent(HeapFlowState::empty()->assign('$x', $integer, $points)));
        self::assertFalse($heap->equivalent($heap->assign('$x', $string, $points)));
    }
}
