<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractHeap;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ControlFlowGraph;
use KaririCode\Parser\Core\Semantic\DataFlowOptions;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\PointsToState;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractMemoryAlgebraTest extends TestCase
{
    #[Test]
    public function escapeJoinAndTransitiveReachability(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $c = new HeapRegion(HeapRegionKind::Object_, 'c');
        $pa = PointsToSet::region($a);
        $pb = PointsToSet::region($b);
        $pc = PointsToSet::region($c);
        $empty = EscapeState::empty();
        $root = $empty->expose($pa);
        $ab = $empty->link($pa, $pb);
        $bc = $empty->link($pb, $pc);
        $values = [$empty, $root, $ab, $bc, $root->join($ab), $empty->invalidate()];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            foreach ($values as $y) {
                $joined = $x->join($y);
                self::assertTrue($joined->equivalent($y->join($x)));
                foreach ([$a, $b, $c] as $region) {
                    self::assertTrue(!($x->mayEscape($region) || $y->mayEscape($region)) || $joined->mayEscape($region));
                }
                foreach ($values as $z) {
                    self::assertTrue($joined->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }
        self::assertTrue($root->join($ab)->join($bc)->mayEscape($c));
        self::assertFalse($ab->join($bc)->mayEscape($c));
    }

    #[Test]
    public function heapJoinDropsOnlyUnprovedFacts(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $x = MemoryLocation::property($region, 'x');
        $y = MemoryLocation::property($region, 'y');
        $int = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        $empty = AbstractHeap::empty();
        $a = $empty->write(location: $x, type: $int, singleton: true, points: PointsToSet::nonHeap());
        $b = $empty->write(location: $x, type: $string, singleton: true, points: PointsToSet::nonHeap());
        $c = $a->write(location: $y, type: $string, singleton: true, points: PointsToSet::nonHeap());
        $values = [$empty, $a, $b, $c, $empty->invalidate()];
        foreach ($values as $left) {
            self::assertTrue($left->join($left)->equivalent($left));
            foreach ($values as $right) {
                $joined = $left->join($right);
                self::assertTrue($joined->equivalent($right->join($left)));
                foreach ([$x, $y] as $field) {
                    self::assertTrue($left->read($field)->isSubtypeOf($joined->read($field)));
                    self::assertTrue($right->read($field)->isSubtypeOf($joined->read($field)));
                }
                foreach ($values as $third) {
                    self::assertTrue($joined->join($third)->equivalent($left->join($right->join($third))));
                }
            }
        }
        self::assertTrue($a->join($b)->read($x)->equivalent($int->join($string)));
        self::assertTrue($a->join($c)->read($y)->isUnknown());
        self::assertTrue($a->read($x)->equivalent($int));
    }

    #[Test]
    public function pointsToStateJoinIsIndependentOfPredecessorOrder(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'site');
        $empty = PointsToState::empty();
        $one = $empty->allocate('$x', $region);
        $many = $one->allocate('$x', $region);
        $values = [$empty, $one, $many, $one->assign('$x', PointsToSet::nonHeap()), $empty->invalidate()];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            foreach ($values as $y) {
                $joined = $x->join($y);
                self::assertTrue($joined->equivalent($y->join($x)));
                self::assertSame($x->multiplicity($region)->join($y->multiplicity($region)), $joined->multiplicity($region));
                foreach ($values as $z) {
                    self::assertTrue($joined->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }
        self::assertNotNull($one->uniqueObjectRegion('$x'));
        self::assertNull($one->join($many)->uniqueObjectRegion('$x'));
    }

    #[Test]
    public function closedShapeJoinLawsBelowResourceLimits(): void
    {
        $empty = ArraySnapshot::empty();
        $a = $empty->write('x', self::cell(Kind::Integer));
        $b = $empty->write('x', self::cell(Kind::String_));
        $c = $empty->write('y', self::cell(Kind::True_));
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNotNull($c);
        $ab = $a->join($b);
        self::assertNotNull($ab);
        $values = [$empty, $a, $b, $c, $ab];
        foreach ($values as $x) {
            self::assertNotNull($same = $x->join($x));
            self::assertTrue($same->equivalent($x));
            foreach ($values as $y) {
                self::assertNotNull($joined = $x->join($y));
                self::assertNotNull($reverse = $y->join($x));
                self::assertTrue($joined->equivalent($reverse));
                foreach ($values as $z) {
                    self::assertNotNull($yz = $y->join($z));
                    self::assertNotNull($left = $joined->join($z));
                    self::assertNotNull($right = $x->join($yz));
                    self::assertTrue($left->equivalent($right));
                }
            }
        }
        self::assertNotNull($optional = $empty->join($a));
        self::assertSame(ArrayKeyPresence::Optional, $optional->presence('x'));
        self::assertNull($optional->read('x'));
        self::assertSame(ArrayKeyPresence::Required, $a->presence('x'));
    }

    #[Test]
    public function openShapeJoinPreservesKeyCategoryCorrelation(): void
    {
        $empty = ArraySnapshot::empty();
        $integer = $empty->writeUnknown(self::cell(Kind::Integer), true);
        $mixed = $empty->writeUnknown(self::cell(Kind::String_), false);
        $explicit = $empty->write('x', self::cell(Kind::Float_));
        self::assertNotNull($integer);
        self::assertNotNull($mixed);
        self::assertNotNull($explicit);
        self::assertNotNull($ab = $integer->join($mixed));
        self::assertNotNull($bc = $mixed->join($explicit));
        self::assertNotNull($left = $ab->join($explicit));
        self::assertNotNull($right = $integer->join($bc));
        self::assertTrue($left->equivalent($right));
        foreach ([$left, $right] as $joined) {
            self::assertSame(ArrayKeyPresence::Optional, $joined->presence('x'));
            self::assertNotNull($cell = $joined->readIfPresent('x'));
            self::assertTrue($cell->type->contains(Kind::String_));
            self::assertTrue($cell->type->contains(Kind::Float_));
            self::assertFalse($cell->type->contains(Kind::Integer));
            self::assertNotNull($tail = $joined->readIfPresent(10));
            self::assertTrue($tail->type->contains(Kind::Integer));
            self::assertTrue($tail->type->contains(Kind::String_));
        }
    }

    #[Test]
    public function fixedPointConvergesAndIsIndependentOfSuccessorOrder(): void
    {
        $span = Span::zero();
        $assign = new AssignNode(
            operator: TokenKind::Assign,
            target: new VariableNode('$x', $span),
            value: new LiteralNode(literalKind: TokenKind::LiteralString, value: "'s'", nodeSpan: $span),
            nodeSpan: $span,
        );
        $initial = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::Integer));
        $back = ['to' => 2, 'kind' => FlowEdgeKind::Next];
        $exit = ['to' => 1, 'kind' => FlowEdgeKind::Next];
        $expected = AbstractType::of(Kind::Integer, Kind::String_);
        foreach ([[$back, $exit], [$exit, $back]] as $edges) {
            $graph = new ControlFlowGraph(entry: 0, exit: 1, vertices: [null, null, null, $assign], edges: [
                0 => [$back],
                2 => $edges === [$back, $exit] ? [['to' => 3, 'kind' => FlowEdgeKind::Next], $exit] : [$exit, ['to' => 3, 'kind' => FlowEdgeKind::Next]],
                3 => [$back],
            ]);
            $domain = new PhpTypeTransfer();
            $result = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial, options: new DataFlowOptions(maxSteps: 32));
            self::assertNotNull($result);
            self::assertTrue($result[2]->typeOf('$x')->equivalent($expected));
            self::assertTrue($result[1]->typeOf('$x')->equivalent($expected));
            self::assertNull(DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $initial, options: new DataFlowOptions(maxSteps: 1)));
        }
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
