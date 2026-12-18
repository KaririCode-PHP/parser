<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceCellState;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReferenceCellStateTest extends TestCase
{
    #[Test]
    public function localAndHeapSlotsHaveCanonicalDistinctIdentity(): void
    {
        $local = ReferenceSlot::local('$x');
        $region = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $property = ReferenceSlot::heap(MemoryLocation::property(region: $region, name: 'x', declaringClass: 'A'));
        $same = ReferenceSlot::heap(MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a'));
        $other = ReferenceSlot::heap(MemoryLocation::property(region: $region, name: 'x', declaringClass: 'B'));
        self::assertTrue($property->equivalent($same));
        self::assertNotSame($property->aliasKey(), $local->aliasKey());
        self::assertFalse($property->equivalent($other));
        self::assertFalse($local->equivalent(ReferenceSlot::local('$X')));
    }

    #[Test]
    public function arraySlotsNormalizeKeysAndSeparateStorage(): void
    {
        $a = new HeapRegion(HeapRegionKind::Array_, 'logical:a');
        $b = new HeapRegion(HeapRegionKind::Array_, 'logical:b');
        $first = ReferenceSlot::heap(MemoryLocation::element($a, 1));
        self::assertTrue($first->equivalent(ReferenceSlot::heap(MemoryLocation::element($a, '1'))));
        self::assertFalse($first->equivalent(ReferenceSlot::heap(MemoryLocation::element($a, '01'))));
        self::assertFalse($first->equivalent(ReferenceSlot::heap(MemoryLocation::element($b, 1))));
    }

    #[Test]
    public function strongWritePropagatesAcrossLocalPropertyAndArraySlots(): void
    {
        $local = ReferenceSlot::local('$x');
        $field = self::field('a');
        $element = self::element('a');
        $initial = ReferenceCellState::empty()->write($local, self::cell(Kind::Integer));
        $bound = $initial->bind($field, $local)->bind($element, $field);
        $updated = $bound->write($element, self::cell(Kind::False_));
        self::assertTrue($bound->mustAlias($local, $element));

        foreach ([$local, $field, $element] as $slot) {
            self::assertTrue($updated->read($slot)->equivalent(self::cell(Kind::False_)));
        }

        self::assertTrue($initial->read($local)->equivalent(self::cell(Kind::Integer)));
        self::assertTrue($initial->read($field)->isUnknown());
    }

    #[Test]
    public function possibleReferenceRequiresWeakUpdate(): void
    {
        $local = ReferenceSlot::local('$x');
        $field = self::field('a');
        $initial = ReferenceCellState::empty()->write($local, self::cell(Kind::Integer))->write($field, self::cell(Kind::String_));
        $joined = $initial->join($initial->bind($field, $local));
        self::assertFalse($joined->mustAlias($field, $local));
        self::assertTrue($joined->mayAlias($field, $local));
        $updated = $joined->write($field, self::cell(Kind::False_));
        self::assertTrue($updated->read($local)->type->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($updated->read($field)->equivalent(self::cell(Kind::False_)));
    }

    #[Test]
    public function rebindAndDetachDoNotOverwriteFormerGroup(): void
    {
        $local = ReferenceSlot::local('$x');
        $field = self::field('a');
        $element = self::element('a');
        $initial = ReferenceCellState::empty()->write($local, self::cell(Kind::Integer))->bind($field, $local);
        $rebound = $initial->write($element, self::cell(Kind::String_))->bind($field, $element);
        $updated = $rebound->write($field, self::cell(Kind::False_));

        self::assertFalse($rebound->mayAlias($local, $field));
        self::assertTrue($updated->read($local)->equivalent(self::cell(Kind::Integer)));
        self::assertTrue($updated->read($element)->equivalent(self::cell(Kind::False_)));
        $detached = $updated->detach($field);
        self::assertTrue($detached->read($field)->isUnknown());
        self::assertFalse($detached->mayAlias($field, $element));
        self::assertTrue($detached->read($element)->equivalent(self::cell(Kind::False_)));
    }

    #[Test]
    public function explicitArrayCopyDistinguishesValueAndReferenceSharing(): void
    {
        $source = self::element('a');
        $valueCopy = self::element('b');
        $referenceCopy = self::element('c');
        $local = ReferenceSlot::local('$x');
        $initial = ReferenceCellState::empty()->write($source, self::cell(Kind::Integer));
        $bound = $initial->copyValue($valueCopy, $source)->bind($local, $source)->bind($referenceCopy, $source);
        $updated = $bound->write($referenceCopy, self::cell(Kind::False_));

        self::assertTrue($updated->read($valueCopy)->equivalent(self::cell(Kind::Integer)));
        self::assertTrue($updated->read($source)->equivalent(self::cell(Kind::False_)));
        self::assertTrue($updated->read($local)->equivalent(self::cell(Kind::False_)));
        self::assertFalse($bound->mayAlias($source, $valueCopy));
    }

    #[Test]
    public function objectIdentityDoesNotImplyReferenceAlias(): void
    {
        $a = ReferenceSlot::local('$a');
        $b = ReferenceSlot::local('$b');
        $object = new HeapRegion(HeapRegionKind::Object_, 'site');
        $value = new HeapCell(AbstractType::of(Kind::Object_), PointsToSet::region($object));
        $state = ReferenceCellState::empty()->write($a, $value)->copyValue($b, $a);
        self::assertFalse($state->mayAlias($a, $b));
        self::assertTrue($state->read($a)->points->equivalent($state->read($b)->points));
        self::assertTrue($state->write($b, self::cell(Kind::Null_))->read($a)->equivalent($value));
    }

    #[Test]
    public function joinLawsAndUnknownFacts(): void
    {
        $a = ReferenceSlot::local('$a');
        $b = self::field('a');
        $c = self::element('a');
        $initial = ReferenceCellState::empty()->write($a, self::cell(Kind::Integer));
        $left = $initial->bind($b, $a);
        $right = $initial->bind($c, $a);

        self::assertTrue($left->join($right)->equivalent($right->join($left)));
        self::assertTrue($left->join($left)->equivalent($left));
        self::assertTrue($initial->join($left)->join($right)->equivalent($initial->join($left->join($right))));
        self::assertTrue($left->join($initial)->read($b)->isUnknown());
        self::assertFalse($left->equivalent($right));
    }

    #[Test]
    public function unknownExposureSaturatesAllReferenceFacts(): void
    {
        $a = ReferenceSlot::local('$a');
        $b = self::field('a');
        $state = ReferenceCellState::empty()->write($a, self::cell(Kind::Integer))->bind($b, $a);
        $saturated = $state->invalidate();
        self::assertTrue($saturated->isSaturated);
        self::assertTrue($saturated->mayAlias($a, $b));
        self::assertFalse($saturated->mustAlias($a, $b));
        self::assertTrue($saturated->read($a)->isUnknown());
        self::assertSame($saturated, $saturated->write($a, self::cell(Kind::Integer)));
        self::assertTrue($state->join($saturated)->equivalent($saturated));
    }

    #[Test]
    public function pairBudgetSaturates(): void
    {
        $root = ReferenceSlot::local('$root');
        $state = ReferenceCellState::empty();

        for ($i = 0; $i < 44; ++$i) {
            $state = $state->bind(self::element((string) $i), $root);
        }

        self::assertFalse($state->isSaturated);
        self::assertTrue($state->bind(self::element('extra'), $root)->isSaturated);
    }

    #[Test]
    public function factBudgetSaturates(): void
    {
        $state = ReferenceCellState::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $state = $state->write(self::element((string) $i), self::cell(Kind::Integer));
        }

        self::assertFalse($state->isSaturated);
        self::assertTrue($state->write(self::element('extra'), self::cell(Kind::Integer))->isSaturated);
    }

    #[Test]
    public function dynamicLocalSlotRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReferenceSlot::local('$$x');
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }

    private static function field(string $site): ReferenceSlot
    {
        return ReferenceSlot::heap(MemoryLocation::property(new HeapRegion(HeapRegionKind::Object_, $site), 'x'));
    }

    private static function element(string $site): ReferenceSlot
    {
        return ReferenceSlot::heap(MemoryLocation::element(new HeapRegion(HeapRegionKind::Array_, $site), 0));
    }
}
