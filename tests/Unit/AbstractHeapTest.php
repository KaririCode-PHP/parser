<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractHeap;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractHeapTest extends TestCase
{
    #[Test]
    public function allocationRegionsSeparateKindAndSite(): void
    {
        $object = new HeapRegion(HeapRegionKind::Object_, 'file:12');
        $array = new HeapRegion(HeapRegionKind::Array_, 'file:12');
        self::assertFalse($object->equivalent($array));
        self::assertNotSame($object->key(), $array->key());
        self::assertTrue($object->equivalent(new HeapRegion(HeapRegionKind::Object_, 'file:12')));
        self::assertFalse($object->equivalent(new HeapRegion(HeapRegionKind::Object_, 'file:13')));
    }

    #[Test]
    public function propertiesPreserveCaseAndSeparatePrivateSlots(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'site');
        $first = MemoryLocation::property(region: $region, name: 'value', declaringClass: '\App\A');
        $same = MemoryLocation::property(region: $region, name: 'value', declaringClass: 'app\a');
        $second = MemoryLocation::property(region: $region, name: 'value', declaringClass: 'App\B');
        self::assertTrue($first->equivalent($same));
        self::assertFalse($first->equivalent($second));
        self::assertNotSame($first->key(), $second->key());
        self::assertFalse(MemoryLocation::property($region, 'x')->equivalent(MemoryLocation::property($region, 'X')));
    }

    #[Test]
    public function arrayKeysUseNativePhpNormalization(): void
    {
        $region = new HeapRegion(HeapRegionKind::Array_, 'site');
        self::assertTrue(MemoryLocation::element($region, 12)->equivalent(MemoryLocation::element($region, '12')));
        self::assertFalse(MemoryLocation::element($region, 12)->equivalent(MemoryLocation::element($region, '012')));
        self::assertFalse(MemoryLocation::element($region, 12)->equivalent(MemoryLocation::element($region, '+12')));
        self::assertTrue(MemoryLocation::element($region, -1)->equivalent(MemoryLocation::element($region, '-1')));
        self::assertFalse(MemoryLocation::element($region, 0)->equivalent(MemoryLocation::element($region, '')));
    }

    #[Test]
    public function strongAndWeakUpdatesAreDistinctAndImmutable(): void
    {
        $cell = MemoryLocation::property(new HeapRegion(HeapRegionKind::Object_, 'site'), 'x');
        $empty = AbstractHeap::empty();
        $int = AbstractType::of(Kind::Integer);
        $false = AbstractType::of(Kind::False_);
        self::assertTrue($empty->write($cell, $int)->read($cell)->isUnknown());
        $initial = $empty->write(location: $cell, type: $int, singleton: true);
        $weak = $initial->write($cell, $false);
        $strong = $initial->write(location: $cell, type: $false, singleton: true);
        self::assertTrue($empty->read($cell)->isUnknown());
        self::assertTrue($initial->read($cell)->equivalent($int));
        self::assertTrue($weak->read($cell)->equivalent($int->join($false)));
        self::assertTrue($strong->read($cell)->equivalent($false));
    }

    #[Test]
    public function joinRetainsOnlyFactsKnownOnBothPaths(): void
    {
        $region = new HeapRegion(HeapRegionKind::Array_, 'site');
        $x = MemoryLocation::element($region, 'x');
        $y = MemoryLocation::element($region, 'y');
        $int = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        $left = AbstractHeap::empty()->write(location: $x, type: $int, singleton: true)->write(location: $y, type: $int, singleton: true);
        $right = AbstractHeap::empty()->write(location: $x, type: $string, singleton: true);
        $joined = $left->join($right);
        self::assertTrue($joined->read($x)->equivalent($int->join($string)));
        self::assertTrue($joined->read($y)->isUnknown());
        self::assertTrue($joined->equivalent($right->join($left)));
        self::assertTrue($left->join($left)->equivalent($left));
        self::assertTrue($left->join(AbstractHeap::empty())->equivalent(AbstractHeap::empty()));
    }

    #[Test]
    public function regionInvalidationDoesNotLeakIntoOtherRegions(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'a:p:0::x');
        $x = MemoryLocation::property($a, 'x');
        $y = MemoryLocation::property($b, 'x');
        $int = AbstractType::of(Kind::Integer);
        $heap = AbstractHeap::empty()->write(location: $x, type: $int, singleton: true)->write(location: $y, type: $int, singleton: true);
        $forgotten = $heap->forgetRegion($a);
        self::assertTrue($forgotten->read($x)->isUnknown());
        self::assertTrue($forgotten->read($y)->equivalent($int));
        self::assertTrue($heap->read($x)->equivalent($int));
    }

    #[Test]
    public function saturationIsAbsorbing(): void
    {
        $region = new HeapRegion(HeapRegionKind::Array_, 'site');
        $int = AbstractType::of(Kind::Integer);
        $heap = AbstractHeap::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $heap = $heap->write(location: MemoryLocation::element($region, $i), type: $int, singleton: true);
        }

        self::assertFalse($heap->isSaturated);
        $extra = MemoryLocation::element($region, 1024);
        $saturated = $heap->write(location: $extra, type: $int, singleton: true);
        self::assertTrue($saturated->isSaturated);
        self::assertTrue($saturated->read(MemoryLocation::element($region, 0))->isUnknown());
        self::assertSame($saturated, $saturated->write(location: $extra, type: $int, singleton: true));
        self::assertSame($saturated, $saturated->forgetRegion($region));
        self::assertTrue($heap->join($saturated)->equivalent($saturated));
        self::assertFalse($saturated->equivalent(AbstractHeap::empty()));
    }

    #[Test]
    public function heapPointsToJoinAndLegacyWrite(): void
    {
        $owner = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $cell = MemoryLocation::property($owner, 'child');
        $type = AbstractType::of(Kind::Object_);
        $left = AbstractHeap::empty()->write(location: $cell, type: $type, singleton: true, points: PointsToSet::region($a));
        $right = AbstractHeap::empty()->write(location: $cell, type: $type, singleton: true, points: PointsToSet::region($b));
        $joined = $left->join($right);

        self::assertCount(2, $joined->readPoints($cell)->regions());
        self::assertTrue($joined->equivalent($right->join($left)));
        self::assertFalse($left->equivalent($right));
        self::assertTrue($left->write(location: $cell, type: $type, singleton: true)->readPoints($cell)->isUnknown);
        self::assertTrue($left->join(AbstractHeap::empty())->readPoints($cell)->isUnknown);
        self::assertTrue($left->forgetRegion($owner)->readPoints($cell)->isUnknown);
        self::assertTrue($left->invalidate()->readPoints($cell)->isUnknown);
    }

    #[Test]
    public function weakPointsToUpdateRetainsPreviousTargets(): void
    {
        $owner = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $cell = MemoryLocation::property($owner, 'child');
        $type = AbstractType::of(Kind::Object_);
        $heap = AbstractHeap::empty()->write(location: $cell, type: $type, singleton: true, points: PointsToSet::region($a));
        $updated = $heap->write(location: $cell, type: AbstractType::of(Kind::Null_), points: PointsToSet::nonHeap());

        self::assertTrue($updated->readPoints($cell)->mayBeNonHeap);
        self::assertCount(1, $updated->readPoints($cell)->regions());
        self::assertNull($updated->readPoints($cell)->singletonRegion());
        self::assertSame($a, $heap->readPoints($cell)->singletonRegion());
    }

    #[Test]
    public function pointsOnlyFactsCountAgainstHeapCellBudget(): void
    {
        $owner = new HeapRegion(HeapRegionKind::Array_, 'owner');
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $heap = AbstractHeap::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $heap = $heap->write(location: MemoryLocation::element($owner, $i), type: AbstractType::unknown(), singleton: true, points: PointsToSet::region($a));
        }

        self::assertFalse($heap->isSaturated);
        $cell = MemoryLocation::element($owner, 1024);
        $heap = $heap->write(location: $cell, type: AbstractType::unknown(), singleton: true, points: PointsToSet::region($a));
        self::assertTrue($heap->isSaturated);
        self::assertTrue($heap->readPoints(MemoryLocation::element($owner, 0))->isUnknown);
    }

    #[Test]
    public function emptyAllocationSiteRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HeapRegion(HeapRegionKind::Array_, '');
    }

    #[Test]
    public function propertyOnArrayRegionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MemoryLocation::property(new HeapRegion(HeapRegionKind::Array_, 'site'), 'x');
    }

    #[Test]
    public function elementOnObjectRegionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MemoryLocation::element(new HeapRegion(HeapRegionKind::Object_, 'site'), 0);
    }

    #[Test]
    public function bottomCannotBeWritten(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AbstractHeap::empty()->write(MemoryLocation::element(new HeapRegion(HeapRegionKind::Array_, 'site'), 0), AbstractType::bottom());
    }
}
