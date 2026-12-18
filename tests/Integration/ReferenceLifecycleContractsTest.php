<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReferenceLifecycleContractsTest extends TestCase
{
    #[Test]
    public function copySkipsDeadSlotButContinuesToLiveSlot(): void
    {
        $source = self::flatState()
            ->registerReferenceElement('$a', 'x')
            ->registerReferenceElement('$a', 'y');
        $source = $source->bindReference('$r', ReferenceSlot::arrayStorageName('$a', 'y'));
        self::assertFalse($source->isInvalidated());
        $copy = $source->copyReferenceArray('$b', '$a');
        self::assertFalse($copy->isInvalidated());
        $snapshot = $copy->arrays->valueOf('$b');
        self::assertNotNull($snapshot);
        self::assertFalse($snapshot->hasReferenceSlot(ReferenceSlot::arrayStorageName('$b', 'x')));
        self::assertTrue($snapshot->hasReferenceSlot(ReferenceSlot::arrayStorageName('$b', 'y')));
        self::assertTrue($copy->types->aliasRelations()->mustAlias('$r', ReferenceSlot::arrayStorageName('$b', 'y')));
        self::assertTrue($copy->arrays->hasPendingPath('$b', ['y']));
        self::assertTrue($copy->arrays->hasPendingPath('$a', ['y']));
        self::assertNull($source->arrays->valueOf('$b'));
    }

    #[Test]
    public function pendingCopyRejectsAliasChangesUntilValueWriteSeparatesBacking(): void
    {
        $source = self::flatState()->registerReferenceElement('$a', 'x');
        $source = $source->bindReference('$r', ReferenceSlot::arrayStorageName('$a', 'x'));
        $copy = $source->copyReferenceArray('$b', '$a');
        self::assertFalse($copy->isInvalidated());
        self::assertTrue($copy->arrays->hasPendingBacking('$a'));
        self::assertTrue($copy->arrays->hasPendingBacking('$b'));

        self::assertTrue($copy->bindReference('$new', '$r')->isInvalidated());
        self::assertTrue($copy->bindReference('$r', '$other')->isInvalidated());
        self::assertTrue($copy->detachReference('$r')->isInvalidated());
        self::assertTrue($copy->registerReferenceElement('$a', 'y')->isInvalidated());
        self::assertTrue($copy->detachArrayElement('$b', 'x')->isInvalidated());
        self::assertTrue($copy->assign('$b', AbstractType::of(Kind::Integer), PointsToSet::nonHeap())->isInvalidated());

        $written = $copy->writeReferencePath('$b', ['x'], self::cell(Kind::String_));
        self::assertFalse($written->isInvalidated());
        self::assertFalse($written->arrays->hasPendingBacking('$a'));
        self::assertFalse($written->arrays->hasPendingBacking('$b'));
        self::assertTrue($written->types->typeOf('$r')->equivalent(AbstractType::of(Kind::String_)));
        self::assertCell($written, '$a', 'x', Kind::String_);
        self::assertCell($written, '$b', 'x', Kind::String_);
        self::assertCell($written, '$b', 'y', Kind::Integer);

        $detached = $written->detachArrayElement('$b', 'x');
        self::assertFalse($detached->isInvalidated());
        self::assertNull($detached->arrays->valueOf('$b')?->read('x'));
        self::assertCell($detached, '$a', 'x', Kind::String_);
        self::assertTrue($detached->types->typeOf('$r')->equivalent(AbstractType::of(Kind::String_)));
        self::assertFalse($detached->types->aliasRelations()->mayAlias('$r', ReferenceSlot::arrayStorageName('$b', 'x')));
        self::assertCell($copy, '$a', 'x', Kind::Integer);
    }

    #[Test]
    public function replacingIndependentArrayRetiresOnlyItsLogicalSlots(): void
    {
        $state = self::flatState()->registerReferenceElement('$a', 'x');
        $slot = ReferenceSlot::arrayStorageName('$a', 'x');
        $state = $state->bindReference('$r', $slot);
        $replaced = $state->assign('$a', AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        self::assertFalse($replaced->isInvalidated());
        self::assertNull($replaced->arrays->valueOf('$a'));
        self::assertTrue($replaced->types->typeOf('$a')->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($replaced->types->typeOf('$r')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($replaced->types->typeOf($slot)->isUnknown());
        self::assertTrue($replaced->points->pointsTo($slot)->isUnknown);
        self::assertFalse($replaced->types->aliasRelations()->mayAlias('$r', $slot));
        self::assertCell($state, '$a', 'x', Kind::Integer);
    }

    #[Test]
    public function uncertainAliasGroupCannotBeCopiedAsDefiniteReference(): void
    {
        $state = self::flatState()->registerReferenceElement('$a', 'x');
        $slot = ReferenceSlot::arrayStorageName('$a', 'x');
        $live = $state->bindReference('$r', $slot);
        $joined = $state->join($live);
        self::assertFalse($joined->isInvalidated());
        self::assertTrue($joined->types->aliasRelations()->mayAlias('$r', $slot));
        self::assertFalse($joined->types->aliasRelations()->mustAlias('$r', $slot));
        self::assertTrue($joined->copyReferenceArray('$b', '$a')->isInvalidated());
        self::assertFalse($live->copyReferenceArray('$b', '$a')->isInvalidated());
        self::assertFalse($state->copyReferenceArray('$b', '$a')->isInvalidated());
    }

    #[Test]
    public function referenceElementBudgetIsGlobalAcrossIndependentOwners(): void
    {
        $shape = self::manyCells();
        $state = HeapFlowState::empty()
            ->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape)
            ->assign('$b', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape);
        for ($i = 0; $i < 64; ++$i) {
            $state = $state->registerReferenceElement('$a', $i);
            self::assertFalse($state->isInvalidated());
        }
        for ($i = 0; $i < 64; ++$i) {
            $state = $state->registerReferenceElement('$b', $i);
            self::assertFalse($state->isInvalidated());
        }

        self::assertCount(64, $state->arrays->referenceLayouts()['$a']);
        self::assertCount(64, $state->arrays->referenceLayouts()['$b']);
        self::assertSame($state, $state->registerReferenceElement('$a', 0));
        $overflow = $state->registerReferenceElement('$b', 64);
        self::assertTrue($overflow->isInvalidated());
        self::assertTrue($overflow->types->isQuarantined());
        self::assertTrue($overflow->points->isSaturated);
        self::assertTrue($overflow->heap->isSaturated);
        self::assertTrue($overflow->escapes->isSaturated);
        self::assertTrue($overflow->arrays->isSaturated);
        self::assertTrue($overflow->assign('$x', AbstractType::of(Kind::Integer), PointsToSet::nonHeap())->equivalent($overflow));

        $released = $state->detachArrayElement('$a', 0);
        self::assertFalse($released->isInvalidated());
        $reused = $released->registerReferenceElement('$b', 64);
        self::assertFalse($reused->isInvalidated());
        self::assertCount(63, $reused->arrays->referenceLayouts()['$a']);
        self::assertCount(65, $reused->arrays->referenceLayouts()['$b']);
    }

    #[Test]
    public function referenceArraySynchronizationRejectsUnknownPointsOrArrayType(): void
    {
        $base = self::flatState()->registerReferenceElement('$a', 'x');
        $slot = ReferenceSlot::arrayStorageName('$a', 'x');
        $valid = $base->assign($slot, AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        self::assertFalse($valid->isInvalidated());
        self::assertCell($valid, '$a', 'x', Kind::String_);
        self::assertTrue($base->assign($slot, AbstractType::of(Kind::String_), PointsToSet::unknown())->isInvalidated());
        self::assertTrue($base->assign($slot, AbstractType::of(Kind::Array_), PointsToSet::nonHeap())->isInvalidated());
        self::assertCell($base, '$a', 'x', Kind::Integer);
    }

    private static function flatState(): HeapFlowState
    {
        $shape = ArraySnapshot::empty()->write('x', self::cell(Kind::Integer));
        self::assertNotNull($shape);
        $shape = $shape->write('y', self::cell(Kind::Integer));
        self::assertNotNull($shape);

        return HeapFlowState::empty()->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape);
    }

    private static function manyCells(): ArraySnapshot
    {
        $shape = ArraySnapshot::empty();
        for ($i = 0; $i < 65; ++$i) {
            $shape = $shape->write($i, self::cell(Kind::Integer));
            self::assertNotNull($shape);
        }

        return $shape;
    }

    private static function assertCell(HeapFlowState $state, string $owner, string $key, Kind $kind): void
    {
        $cell = $state->arrays->valueOf($owner)?->read($key);
        self::assertNotNull($cell);
        self::assertTrue($cell->type->equivalent(AbstractType::of($kind)));
        self::assertTrue($cell->points->equivalent(PointsToSet::nonHeap()));
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
