<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;

$revision = trim((string) shell_exec('git rev-parse HEAD'));
if (preg_match('/\A[0-9a-f]{40}\z/', $revision) !== 1) {
    throw new RuntimeException('Missing revision');
}

$size = 256;
$edges = [];
for ($i = 0; $i < $size - 1; ++$i) {
    $edges[$i][] = ['to' => $i + 1, 'kind' => FlowEdgeKind::Next];
    if ($i > 0) {
        $edges[$i][] = ['to' => $i - 1, 'kind' => FlowEdgeKind::Next];
    }
}
$graph = new ControlFlowGraph(0, $size - 1, array_fill(0, $size, null), $edges);
$initial = HeapFlowState::empty()->assign('$x', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
$domain = new PhpHeapTransfer('semantic-performance');
$expected = range(0, $size - 1);
$times = [];
for ($sample = 0; $sample < 12; ++$sample) {
    $start = hrtime(true);
    for ($iteration = 0; $iteration < 10; ++$iteration) {
        $reachable = $graph->reachable();
        $states = DataFlowSolver::solve($graph, $domain, $initial);
        if ($reachable !== $expected || $states === null || count($states) !== $size) {
            throw new RuntimeException('Reachability or convergence regression');
        }
        foreach ($states as $state) {
            if (!$initial->equivalent($state)) {
                throw new RuntimeException('Abstract state regression');
            }
        }
    }
    if ($sample >= 2) {
        $times[] = (hrtime(true) - $start) / 1e6;
    }
}
sort($times);
echo json_encode([
    'revision' => $revision,
    'workload' => 'cyclic-cfg-256-v1',
    'php_version' => PHP_VERSION,
    'samples_ms' => $times,
    'median_ms' => ($times[4] + $times[5]) / 2,
    'semantic_digest' => hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)),
    'peak_memory_bytes' => memory_get_peak_usage(true),
    'diagnostic_only' => true,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
