<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ExplicitReferenceLiteralEntry;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceLiteralPlan;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeapDecisionContractsTest extends TestCase
{
    #[Test]
    public function propertyWriteRejectsMissingWrongAndEscapedReceivers(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $field = MemoryLocation::property($a, 'value');
        $type = AbstractType::of(Kind::Integer);
        $points = PointsToSet::nonHeap();
        $state = HeapFlowState::empty()
            ->allocate('$a', AbstractType::exactObject('A'), $a)
            ->allocate('$b', AbstractType::exactObject('B'), $b);
        $ok = $state->writeProperty(receiver: '$a', location: $field, type: $type, value: $points);
        self::assertFalse($ok->isInvalidated());
        self::assertTrue($ok->heap->read($field)->equivalent($type));
        self::assertTrue($state->writeProperty(receiver: '$missing', location: $field, type: $type, value: $points)->isInvalidated());
        self::assertTrue($state->writeProperty(receiver: '$b', location: $field, type: $type, value: $points)->isInvalidated());
        $escaped = $ok->expose(PointsToSet::region($a));
        self::assertFalse($escaped->isInvalidated());
        self::assertTrue($escaped->writeProperty(receiver: '$a', location: $field, type: $type, value: $points)->isInvalidated());
        self::assertTrue($ok->heap->read($field)->equivalent($type));
    }

    #[Test]
    public function referencePropertyRequiresSingleUnescapedAllocation(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $field = MemoryLocation::property($region, 'value');
        $type = AbstractType::exactObject('Owner');
        $empty = HeapFlowState::empty();
        $single = $empty->allocate('$owner', $type, $region);
        $initialized = $single->writeProperty(receiver: '$owner', location: $field, type: AbstractType::of(Kind::Integer), value: PointsToSet::nonHeap());
        self::assertFalse($initialized->registerReferenceProperty($field)->isInvalidated());
        self::assertTrue($empty->registerReferenceProperty($field)->isInvalidated());
        $many = $initialized->allocate('$second', $type, $region);
        self::assertFalse($many->isInvalidated());
        self::assertTrue($many->registerReferenceProperty($field)->isInvalidated());
        $escaped = $initialized->expose(PointsToSet::region($region));
        self::assertFalse($escaped->isInvalidated());
        self::assertTrue($escaped->registerReferenceProperty($field)->isInvalidated());
    }

    #[Test]
    public function propertyReferenceRejectsUnknownPointsAndArrayTypeIndependently(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $field = MemoryLocation::property($region, 'value');
        $base = HeapFlowState::empty()
            ->allocate('$owner', AbstractType::exactObject('Owner'), $region)
            ->writeProperty(receiver: '$owner', location: $field, type: AbstractType::of(Kind::Integer), value: PointsToSet::nonHeap())
            ->registerReferenceProperty($field);
        self::assertFalse($base->isInvalidated());
        $slot = ReferenceSlot::heapStorageName($field);
        $aliased = $base->bindReference('$local', $slot);
        $valid = $aliased->assign('$local', AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        self::assertFalse($valid->isInvalidated());
        self::assertTrue($valid->heap->read($field)->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($valid->types->typeOf($slot)->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($aliased->assign('$local', AbstractType::of(Kind::String_), PointsToSet::unknown())->isInvalidated());
        $arrayPoints = PointsToSet::region(new HeapRegion(HeapRegionKind::Array_, 'array'));
        self::assertTrue($aliased->assign('$local', AbstractType::of(Kind::Array_), $arrayPoints)->isInvalidated());
    }

    #[Test]
    public function referencePropertyCapacityIsInclusiveAndRegistrationIdempotent(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'capacity');
        $state = HeapFlowState::empty()->allocate('$owner', AbstractType::exactObject('Owner'), $region);
        $type = AbstractType::of(Kind::Integer);
        $points = PointsToSet::nonHeap();

        for ($i = 0; $i < 128; ++$i) {
            $field = MemoryLocation::property($region, 'p' . $i);
            $state = $state->writeProperty(receiver: '$owner', location: $field, type: $type, value: $points)->registerReferenceProperty($field);
            self::assertFalse($state->isInvalidated());
        }

        self::assertSame($state, $state->registerReferenceProperty(MemoryLocation::property($region, 'p0')));
        $extra = MemoryLocation::property($region, 'overflow');
        $prepared = $state->writeProperty(receiver: '$owner', location: $extra, type: $type, value: $points);
        self::assertFalse($prepared->isInvalidated());
        self::assertTrue($prepared->registerReferenceProperty($extra)->isInvalidated());
        self::assertTrue($state->heap->read(MemoryLocation::property($region, 'p127'))->equivalent($type));
    }

    #[Test]
    public function referenceArraysRejectRebindingOnEitherSide(): void
    {
        $plain = self::shape();
        $state = self::arrayState('$a', $plain)->registerReferenceElement('$a', 'x')
            ->assign('$scalar', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->bindReference('$scalar', '$a')->isInvalidated());
        self::assertTrue($state->bindReference('$a', '$scalar')->isInvalidated());
        $valid = $state->bindReference('$new', '$scalar');
        self::assertFalse($valid->isInvalidated());
        self::assertTrue($valid->types->aliasRelations()->mustAlias('$new', '$scalar'));
    }

    #[Test]
    public function refinementCannotReplaceReferencedOrAliasedShape(): void
    {
        $plain = self::shape();
        $refined = $plain->write('y', self::cell());
        self::assertNotNull($refined);
        $base = self::arrayState('$a', $plain);
        $ok = $base->withRefinedArray('$a', $refined);
        self::assertFalse($ok->isInvalidated());
        self::assertTrue($ok->arrays->valueOf('$a')?->equivalent($refined) === true);

        $referenced = $base->registerReferenceElement('$a', 'x');
        self::assertFalse($referenced->isInvalidated());
        self::assertSame($referenced, $referenced->withRefinedArray('$a', $refined));
        $aliased = $base->bindReference('$b', '$a');
        self::assertFalse($aliased->isInvalidated());
        self::assertSame($aliased, $aliased->withRefinedArray('$a', $refined));
        $snapshot = $referenced->arrays->valueOf('$a');
        self::assertNotNull($snapshot);
        self::assertSame($base, $base->withRefinedArray('$a', $snapshot));
    }

    #[Test]
    public function copyRequiresIndependentUnreferencedDestination(): void
    {
        $plain = self::shape();
        $base = self::arrayState('$source', $plain)
            ->assign('$target', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $plain);
        $valid = $base->copyReferenceArray('$target', '$source');
        self::assertFalse($valid->isInvalidated());
        self::assertTrue($valid->arrays->valueOf('$target')?->equivalent($plain) === true);
        $referenced = $base->registerReferenceElement('$target', 'x');
        self::assertFalse($referenced->isInvalidated());
        self::assertTrue($referenced->copyReferenceArray('$target', '$source')->isInvalidated());
        $aliased = $base->bindReference('$alias', '$target');
        self::assertFalse($aliased->isInvalidated());
        self::assertTrue($aliased->copyReferenceArray('$target', '$source')->isInvalidated());
    }

    #[Test]
    public function explicitLiteralSourcesRejectSelfUnknownTypeAndUnknownPoints(): void
    {
        $scalar = AbstractType::of(Kind::Integer);
        $base = HeapFlowState::empty()
            ->assign('$src', $scalar, PointsToSet::nonHeap())
            ->assign('$out', $scalar, PointsToSet::nonHeap())
            ->assign('$unknownType', AbstractType::unknown(), PointsToSet::nonHeap())
            ->assign('$unknownPoints', $scalar, PointsToSet::unknown());
        $plan = new ReferenceLiteralPlan(snapshot: self::shape(), entries: [], explicitEntries: [
            new ExplicitReferenceLiteralEntry(['x'], new VariableNode('$src', Span::zero())),
        ]);
        $valid = $base->assignExplicitReferenceLiteral('$out', $plan, ['$src']);
        self::assertFalse($valid->isInvalidated());
        $slot = ReferenceSlot::arrayPathStorageName('$out', ['x']);
        self::assertTrue($valid->types->aliasRelations()->mustAlias('$src', $slot));
        foreach (['$out', '$unknownType', '$unknownPoints'] as $source) {
            self::assertTrue($base->assignExplicitReferenceLiteral('$out', $plan, [$source])->isInvalidated());
        }
        self::assertTrue($base->assignExplicitReferenceLiteral('$out', $plan, [])->isInvalidated());
        self::assertTrue($base->assignReferenceLiteral('$out', $plan)->isInvalidated());
    }

    private static function cell(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }

    private static function shape(): ArraySnapshot
    {
        $shape = ArraySnapshot::empty()->write('x', self::cell());
        self::assertNotNull($shape);

        return $shape;
    }

    private static function arrayState(string $name, ArraySnapshot $shape): HeapFlowState
    {
        return HeapFlowState::empty()->assign(name: $name, type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $shape);
    }
}
