<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeapFlowResidualContractsTest extends TestCase
{
    #[Test]
    public function receiverRefinementPreservesUnrelatedFactsAndRejectsImpossibleTypes(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $typeA = AbstractType::exactObject('A');
        $typeB = AbstractType::exactObject('B');
        $left = HeapFlowState::empty()->allocate('$receiver', $typeA, $a);
        $right = HeapFlowState::empty()->allocate('$receiver', $typeB, $b);
        $state = $left->join($right)->assign('$untouched', AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        self::assertFalse($state->isInvalidated());
        $refined = $state->receiverAlternative('$receiver', $typeA, $a);
        self::assertNotNull($refined);
        self::assertTrue($refined->types->typeOf('$receiver')->equivalent($typeA));
        self::assertTrue($refined->points->pointsTo('$receiver')->equivalent(PointsToSet::region($a)));
        self::assertTrue($refined->types->typeOf('$untouched')->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($state->types->typeOf('$receiver')->equivalent($typeA->join($typeB)));
        self::assertNull($state->receiverAlternative('$receiver', AbstractType::of(Kind::Integer), $a));
        $aliased = $state->bindReference('$alias', '$receiver');
        self::assertFalse($aliased->isInvalidated());
        self::assertNull($aliased->receiverAlternative('$receiver', $typeA, $a));
        self::assertNull($state->invalidate()->receiverAlternative('$receiver', $typeA, $a));
    }

    #[Test]
    public function receiverRefinementCannotBypassRegisteredPropertySynchronization(): void
    {
        $owner = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $value = new HeapRegion(HeapRegionKind::Object_, 'value');
        $field = MemoryLocation::property($owner, 'item');
        $valueType = AbstractType::exactObject('Item');
        $state = HeapFlowState::empty()
            ->allocate('$owner', AbstractType::exactObject('Owner'), $owner)
            ->allocate('$value', $valueType, $value)
            ->writeProperty(receiver: '$owner', location: $field, type: $valueType, value: PointsToSet::region($value))
            ->registerReferenceProperty($field);
        self::assertFalse($state->isInvalidated());
        $slot = ReferenceSlot::heapStorageName($field);
        self::assertTrue($state->hasPropertyReference($field));
        self::assertNull($state->receiverAlternative($slot, $valueType, $value));
        self::assertNotNull($state->receiverAlternative('$value', $valueType, $value));
        self::assertTrue($state->heap->read($field)->equivalent($valueType));
    }

    #[Test]
    public function receiverRefinementCannotInventUnreachableAllocationRegion(): void
    {
        $known = new HeapRegion(HeapRegionKind::Object_, 'known');
        $other = new HeapRegion(HeapRegionKind::Object_, 'other');
        $type = AbstractType::exactObject('Item');
        $state = HeapFlowState::empty()->allocate('$receiver', $type, $known)->allocate('$other', $type, $other);

        self::assertFalse($state->isInvalidated());
        self::assertNull($state->receiverAlternative('$receiver', $type, $other));
        self::assertNull($state->receiverAlternative('$missing', $type, $known));
        self::assertTrue($state->points->pointsTo('$receiver')->equivalent(PointsToSet::region($known)));

        $canonical = new HeapRegion(HeapRegionKind::Object_, 'known');
        $refined = $state->receiverAlternative('$receiver', $type, $canonical);
        self::assertNotNull($refined);
        self::assertTrue($refined->equivalent($state));
    }

    #[Test]
    public function receiverRefinementRejectsUnknownNonHeapAndNonObjectRegions(): void
    {
        $object = new HeapRegion(HeapRegionKind::Object_, 'object');
        $array = new HeapRegion(HeapRegionKind::Array_, 'array');
        $type = AbstractType::exactObject('Item');
        $base = HeapFlowState::empty()->allocate('$receiver', $type, $object);
        $unknown = $base->assign('$receiver', $type, PointsToSet::unknown());
        $mixed = $base->assign('$receiver', $type, PointsToSet::region($object)->join(PointsToSet::nonHeap()));
        $nonObject = $base->assign('$receiver', $type, PointsToSet::region($array));

        self::assertNull($unknown->receiverAlternative('$receiver', $type, $object));
        self::assertNull($mixed->receiverAlternative('$receiver', $type, $object));
        self::assertNull($nonObject->receiverAlternative('$receiver', $type, $array));
    }

    #[Test]
    public function receiverRefinementCannotBypassRegisteredArraySynchronization(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $typeA = AbstractType::exactObject('A');
        $typeB = AbstractType::exactObject('B');
        $type = $typeA->join($typeB);
        $points = PointsToSet::region($a)->join(PointsToSet::region($b));
        $shape = ArraySnapshot::empty()->write('item', new HeapCell($type, $points));
        self::assertNotNull($shape);

        $state = HeapFlowState::empty()->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape)
            ->registerReferenceElement('$a', 'item');
        self::assertFalse($state->isInvalidated());
        $slot = ReferenceSlot::arrayStorageName('$a', 'item');
        self::assertTrue($state->types->typeOf($slot)->equivalent($type));
        self::assertTrue($state->points->pointsTo($slot)->equivalent($points));
        self::assertNull($state->receiverAlternative($slot, $typeA, $a));
        $cell = $state->arrays->valueOf('$a')?->read('item');
        self::assertNotNull($cell);
        self::assertTrue($cell->type->equivalent($type));
        self::assertTrue($cell->points->equivalent($points));
    }

    #[Test]
    public function independentCellKeysAreReplacedButAliasWritesRemainConservative(): void
    {
        $integer = self::cell(Kind::Integer);
        $string = self::cell(Kind::String_);
        $base = HeapFlowState::empty()->assignCell('$x', $integer, [1, 2]);
        self::assertSame([1, 2], $base->types->keyCandidates('$x'));
        $updated = $base->assignCell('$x', $string, ['name']);
        self::assertSame(['name'], $updated->types->keyCandidates('$x'));
        self::assertSame([1, 2], $base->types->keyCandidates('$x'));
        $cleared = $updated->assignCell('$x', $string, null);
        self::assertNull($cleared->types->keyCandidates('$x'));
        self::assertTrue($cleared->types->typeOf('$x')->equivalent($string->type));

        $aliased = $base->bindReference('$alias', '$x')->assignCell('$x', $string, ['name']);
        self::assertFalse($aliased->isInvalidated());
        self::assertTrue($aliased->types->typeOf('$alias')->equivalent($string->type));
        self::assertNull($aliased->types->keyCandidates('$x'));
        self::assertNull($aliased->types->keyCandidates('$alias'));
        $invalid = $base->invalidate();
        self::assertTrue($invalid->assignCell('$x', $string, ['name'])->equivalent($invalid));
    }

    #[Test]
    public function allocationRetiresOldReferenceSlotsWithoutDestroyingLiveLocal(): void
    {
        $state = self::source();
        $slot = ReferenceSlot::arrayStorageName('$a', 'x');
        $region = new HeapRegion(HeapRegionKind::Object_, 'replacement');
        $object = AbstractType::exactObject('Replacement');
        $allocated = $state->allocate('$a', $object, $region);
        self::assertFalse($allocated->isInvalidated());
        self::assertNull($allocated->arrays->valueOf('$a'));
        self::assertTrue($allocated->types->typeOf('$a')->equivalent($object));
        self::assertTrue($allocated->points->pointsTo('$a')->equivalent(PointsToSet::region($region)));
        self::assertTrue($allocated->types->typeOf('$r')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($allocated->types->typeOf($slot)->isUnknown());
        self::assertFalse($allocated->types->aliasRelations()->mayAlias('$r', $slot));
        self::assertTrue($state->types->aliasRelations()->mustAlias('$r', $slot));
        $pending = $state->copyReferenceArray('$b', '$a');
        self::assertFalse($pending->isInvalidated());
        self::assertTrue($pending->allocate('$a', $object, $region)->isInvalidated());
    }

    #[Test]
    public function insertionRejectsMissingAndIneligibleOwnersIndependently(): void
    {
        $base = self::source()->assign(name: '$target', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: ArraySnapshot::empty());
        self::assertFalse($base->isInvalidated());
        self::assertTrue($base->insertReferenceArray('$missing', ['nested'], '$a')->isInvalidated());
        self::assertTrue($base->insertReferenceArray('$target', ['nested'], '$missing', ['x'])->isInvalidated());
        self::assertTrue($base->insertReferenceArray('$target', ['nested'], '$a', ['absent'])->isInvalidated());
        self::assertTrue($base->insertReferenceArray('$a', ['nested'], '$a')->isInvalidated());
        $aliasedTarget = $base->bindReference('$alias', '$target');
        self::assertFalse($aliasedTarget->isInvalidated());
        self::assertTrue($aliasedTarget->insertReferenceArray('$target', ['nested'], '$a')->isInvalidated());
        $pending = $base->copyReferenceArray('$b', '$a');
        self::assertFalse($pending->isInvalidated());
        self::assertTrue($pending->insertReferenceArray('$target', ['nested'], '$a')->isInvalidated());
        $targetRef = $base->writeArrayElement('$target', 'nested', self::cell(Kind::Integer))->registerReferenceElement('$target', 'nested');
        self::assertFalse($targetRef->isInvalidated());
        self::assertTrue($targetRef->insertReferenceArray('$target', ['nested'], '$a')->isInvalidated());
    }

    #[Test]
    public function insertedLiveReferencePropagatesAfterNestedBackingSeparation(): void
    {
        $source = self::source()->assign(name: '$target', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: ArraySnapshot::empty());
        $inserted = $source->insertReferenceArray('$target', ['nested'], '$a');
        self::assertFalse($inserted->isInvalidated());
        $destination = ReferenceSlot::arrayPathStorageName('$target', ['nested', 'x']);
        self::assertTrue($inserted->types->aliasRelations()->mustAlias('$r', $destination));
        self::assertTrue($inserted->arrays->hasPendingPath('$target', ['nested', 'x']));
        $written = $inserted->writeReferencePath('$target', ['nested', 'x'], self::cell(Kind::String_));
        self::assertFalse($written->isInvalidated());
        $nested = $written->arrays->valueOf('$target')?->readPath(['nested', 'x']);
        $original = $written->arrays->valueOf('$a')?->read('x');
        self::assertNotNull($nested);
        self::assertNotNull($original);
        self::assertTrue($nested->type->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($original->type->equivalent($nested->type));
        self::assertTrue($written->types->typeOf('$r')->equivalent($nested->type));
        self::assertFalse($written->arrays->hasPendingPath('$target', ['nested', 'x']));
        self::assertTrue($source->types->typeOf('$r')->equivalent(AbstractType::of(Kind::Integer)));
    }

    private static function source(): HeapFlowState
    {
        $shape = ArraySnapshot::empty()->write('x', self::cell(Kind::Integer));
        self::assertNotNull($shape);
        $state = HeapFlowState::empty()
            ->assign(name: '$a', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $shape)
            ->registerReferenceElement('$a', 'x')
            ->bindReference('$r', ReferenceSlot::arrayStorageName('$a', 'x'));
        self::assertFalse($state->isInvalidated());

        return $state;
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
