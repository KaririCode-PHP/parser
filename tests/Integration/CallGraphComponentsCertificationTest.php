<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Semantic\CallGraphComponents;
use PHPUnit\Framework\TestCase;

final class CallGraphComponentsCertificationTest extends TestCase
{
    public function testAllThreeVertexDirectedGraphsMatchReachability(): void
    {
        $vertices = ['a', 'b', 'c'];
        // Nine independently selectable edges, including self-loops.
        for ($mask = 0; $mask < 512; ++$mask) {
            $outgoing = ['a' => [], 'b' => [], 'c' => []];
            $incoming = $outgoing;
            $reach = [];
            $bit = 0;
            foreach ($vertices as $from) {
                foreach ($vertices as $to) {
                    $edge = ($mask & (1 << $bit)) !== 0;
                    if ($edge) {
                        $outgoing[$from][] = $to;
                        $incoming[$to][] = $from;
                    }
                    $reach[$from][$to] = $from === $to || $edge;
                    ++$bit;
                }
            }
            // Independent transitive closure, not another DFS implementation.
            foreach ($vertices as $via) {
                foreach ($vertices as $from) {
                    foreach ($vertices as $to) {
                        $reach[$from][$to] = $reach[$from][$to] || ($reach[$from][$via] && $reach[$via][$to]);
                    }
                }
            }
            $components = CallGraphComponents::compute($outgoing, $incoming);
            $membership = [];
            foreach ($components as $index => $component) {
                self::assertNotEmpty($component);
                foreach ($component as $vertex) {
                    self::assertContains($vertex, $vertices);
                    self::assertArrayNotHasKey($vertex, $membership);
                    $membership[$vertex] = $index;
                }
            }
            self::assertCount(3, $membership);
            foreach ($vertices as $from) {
                foreach ($vertices as $to) {
                    self::assertSame($reach[$from][$to] && $reach[$to][$from], $membership[$from] === $membership[$to], 'graph mask ' . $mask);
                }
            }
        }
    }

    public function testMaximumIndexedCycleAndChainPreservePostorder(): void
    {
        $outgoing = [];
        $incoming = [];
        $vertices = [];
        for ($i = 0; $i < 256; ++$i) {
            $vertices[] = 'v' . $i;
            $outgoing['v' . $i] = ['v' . (($i + 1) % 256)];
            $incoming['v' . $i] = ['v' . (($i + 255) % 256)];
        }
        self::assertSame([[...array_slice($vertices, 1), 'v0']], CallGraphComponents::compute($outgoing, $incoming));

        $outgoing['v255'] = [];
        $incoming['v0'] = [];
        self::assertSame(array_map(static fn(string $vertex): array => [$vertex], $vertices), CallGraphComponents::compute($outgoing, $incoming));
    }

    public function testSharedSuccessorsAndDisconnectedRootsRetainDeterministicOrder(): void
    {
        $outgoing = ['a' => ['b', 'c'], 'b' => ['d'], 'c' => ['d'], 'd' => [], 'e' => ['e']];
        $incoming = ['a' => [], 'b' => ['a'], 'c' => ['a'], 'd' => ['b', 'c'], 'e' => ['e']];
        $expected = [['e'], ['a'], ['c'], ['b'], ['d']];
        self::assertSame($expected, CallGraphComponents::compute($outgoing, $incoming));
        self::assertSame($expected, CallGraphComponents::compute($outgoing, $incoming));
    }
}
