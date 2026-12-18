<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Semantic\CallGraphComponents;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CallGraphComponentsCertificationTest extends TestCase
{
    private const array VERTICES = ['a', 'b', 'c'];

    #[Test]
    public function allThreeVertexDirectedGraphsMatchReachability(): void
    {
        // Nine independently selectable edges, including self-loops.
        for ($mask = 0; $mask < 512; ++$mask) {
            $this->assertGraphMatchesReachability($mask);
        }
    }

    private function assertGraphMatchesReachability(int $mask): void
    {
        $outgoing = ['a' => [], 'b' => [], 'c' => []];
        $incoming = $outgoing;
        $row = ['a' => false, 'b' => false, 'c' => false];
        $reach = ['a' => $row, 'b' => $row, 'c' => $row];
        $bit = 0;

        foreach (self::VERTICES as $from) {
            foreach (self::VERTICES as $to) {
                $edge = ($mask & (1 << $bit)) !== 0;
                if ($edge) {
                    $outgoing[$from][] = $to;
                    $incoming[$to][] = $from;
                }
                $reach[$from][$to] = $from === $to || $edge;
                ++$bit;
            }
        }

        $reach = self::transitiveClosure($reach);
        $membership = $this->assertPartition(CallGraphComponents::compute($outgoing, $incoming));

        foreach (self::VERTICES as $from) {
            foreach (self::VERTICES as $to) {
                self::assertSame($reach[$from][$to] && $reach[$to][$from], $membership[$from] === $membership[$to], 'graph mask ' . $mask);
            }
        }
    }

    /**
     * @param array{a: array{a: bool, b: bool, c: bool}, b: array{a: bool, b: bool, c: bool}, c: array{a: bool, b: bool, c: bool}} $reach
     * @return array{a: array{a: bool, b: bool, c: bool}, b: array{a: bool, b: bool, c: bool}, c: array{a: bool, b: bool, c: bool}}
     */
    private static function transitiveClosure(array $reach): array
    {
        // Independent transitive closure, not another DFS implementation.
        foreach (self::VERTICES as $via) {
            foreach (self::VERTICES as $from) {
                foreach (self::VERTICES as $to) {
                    $reach[$from][$to] = $reach[$from][$to] || ($reach[$from][$via] && $reach[$via][$to]);
                }
            }
        }

        return $reach;
    }

    /**
     * @param list<list<string>> $components
     * @return array{a: int, b: int, c: int}
     */
    private function assertPartition(array $components): array
    {
        $membership = [];
        foreach ($components as $index => $component) {
            self::assertNotEmpty($component);
            foreach ($component as $vertex) {
                self::assertContains($vertex, self::VERTICES);
                self::assertArrayNotHasKey($vertex, $membership);
                $membership[$vertex] = $index;
            }
        }

        self::assertCount(3, $membership);
        self::assertArrayHasKey('a', $membership);
        self::assertArrayHasKey('b', $membership);
        self::assertArrayHasKey('c', $membership);

        return ['a' => $membership['a'], 'b' => $membership['b'], 'c' => $membership['c']];
    }

    #[Test]
    public function maximumIndexedCycleAndChainPreservePostorder(): void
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

    #[Test]
    public function sharedSuccessorsAndDisconnectedRootsRetainDeterministicOrder(): void
    {
        $outgoing = ['a' => ['b', 'c'], 'b' => ['d'], 'c' => ['d'], 'd' => [], 'e' => ['e']];
        $incoming = ['a' => [], 'b' => ['a'], 'c' => ['a'], 'd' => ['b', 'c'], 'e' => ['e']];
        $expected = [['e'], ['a'], ['c'], ['b'], ['d']];
        self::assertSame($expected, CallGraphComponents::compute($outgoing, $incoming));
        self::assertSame($expected, CallGraphComponents::compute($outgoing, $incoming));
    }
}
