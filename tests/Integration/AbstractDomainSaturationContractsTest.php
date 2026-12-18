<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractHeap;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\PointsToState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractDomainSaturationContractsTest extends TestCase
{
    #[Test]
    public function escapeRootCapacityAndSaturationAreIndependentOfGrouping(): void
    {
        $left = EscapeState::empty();
        $right = EscapeState::empty();
        $regions = [];
        for ($i = 0; $i < 1025; ++$i) {
            $region = new HeapRegion(HeapRegionKind::Object_, 'root-' . $i);
            $regions[] = $region;
            if ($i < 512) {
                $left = $left->expose(PointsToSet::region($region));
            } elseif ($i < 1024) {
                $right = $right->expose(PointsToSet::region($region));
            }
        }

        $bounded = $left->join($right);
        self::assertFalse($bounded->isSaturated);
        self::assertCount(1024, $bounded->escapedRegions() ?? []);
        self::assertTrue($bounded->equivalent($right->join($left)));
        self::assertTrue($bounded->equivalent($bounded->expose(PointsToSet::region($regions[0]))));

        $extra = EscapeState::empty()->expose(PointsToSet::region($regions[1024]));
        $overflow = $bounded->join($extra);
        self::assertTrue($overflow->isSaturated);
        self::assertNull($overflow->escapedRegions());
        self::assertTrue($overflow->mayEscape(new HeapRegion(HeapRegionKind::Object_, 'unseen')));
        self::assertTrue($overflow->equivalent($left->join($right->join($extra))));
        self::assertTrue($overflow->equivalent($extra->join($bounded)));
        self::assertTrue($overflow->equivalent($overflow->join(EscapeState::empty())));
    }

    #[Test]
    public function escapeEdgesCountUniquePairsAndSaturateAtTheNextEdge(): void
    {
        $owners = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'owner-0'));
        $targets = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'target-0'));
        for ($i = 1; $i < 32; ++$i) {
            $owners = $owners->join(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'owner-' . $i)));
            $targets = $targets->join(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'target-' . $i)));
        }

        $bounded = EscapeState::empty()->link($owners, $targets);
        self::assertFalse($bounded->isSaturated);
        self::assertTrue($bounded->equivalent($bounded->link($owners, $targets)));
        $rooted = $bounded->expose(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'owner-0')));
        self::assertCount(33, $rooted->escapedRegions() ?? []);
        $extra = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'extra'));
        $overflow = $bounded->link($extra, $extra);
        self::assertTrue($overflow->isSaturated);
        self::assertTrue($overflow->invalidateEscapedHeap(AbstractHeap::empty())->isSaturated);
        self::assertFalse($bounded->isSaturated);
    }

    #[Test]
    public function pointsToAllocationCapacityIsAbsorbingAndOrderIndependent(): void
    {
        $left = PointsToState::empty();
        $right = PointsToState::empty();
        for ($i = 0; $i < 1024; ++$i) {
            $region = new HeapRegion(HeapRegionKind::Object_, 'allocation-' . $i);
            if ($i < 512) {
                $left = $left->allocate('$x', $region);
            } else {
                $right = $right->allocate('$x', $region);
            }
        }

        $bounded = $left->join($right);
        self::assertFalse($bounded->isSaturated);
        self::assertTrue($bounded->equivalent($right->join($left)));
        $known = new HeapRegion(HeapRegionKind::Object_, 'allocation-0');
        self::assertSame(AllocationMultiplicity::AtMostOne, $bounded->multiplicity($known));
        $repeat = $bounded->allocate('$x', $known);
        self::assertFalse($repeat->isSaturated);
        self::assertSame(AllocationMultiplicity::Many, $repeat->multiplicity($known));
        $extra = PointsToState::empty()->allocate('$x', new HeapRegion(HeapRegionKind::Object_, 'extra'));
        $overflow = $bounded->join($extra);
        self::assertTrue($overflow->isSaturated);
        self::assertTrue($overflow->equivalent($left->join($right->join($extra))));
        self::assertTrue($overflow->pointsTo('$x')->isUnknown);
        self::assertSame(AllocationMultiplicity::Many, $overflow->multiplicity($known));
        self::assertTrue($overflow->equivalent($overflow->assign('$x', PointsToSet::nonHeap())));
    }

    #[Test]
    public function heapCellBudgetCountsReplacementAndRejectsNewCellAtCapacity(): void
    {
        $heap = AbstractHeap::empty();
        $owner = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $integer = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        for ($i = 0; $i < 1024; ++$i) {
            $heap = $heap->write(location: MemoryLocation::property($owner, 'p' . $i), type: $integer, singleton: true, points: PointsToSet::nonHeap());
        }

        self::assertFalse($heap->isSaturated);
        $first = MemoryLocation::property($owner, 'p0');
        $updated = $heap->write(location: $first, type: $string, singleton: true, points: PointsToSet::nonHeap());
        self::assertFalse($updated->isSaturated);
        self::assertTrue($updated->read($first)->equivalent($string));
        self::assertTrue($heap->read($first)->equivalent($integer));
        $overflow = $updated->write(location: MemoryLocation::property($owner, 'extra'), type: $integer, singleton: true);
        self::assertTrue($overflow->isSaturated);
        self::assertTrue($overflow->read($first)->isUnknown());
        self::assertTrue($overflow->equivalent($heap->join($overflow)));
        self::assertTrue($overflow->equivalent($overflow->forgetRegion($owner)));
    }
}
