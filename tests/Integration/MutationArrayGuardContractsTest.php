<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayValueState;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\PointsToState;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationArrayGuardContractsTest extends TestCase
{
    #[Test]
    public function candidateBudgetAndReferenceLayoutAreIndependentGuards(): void
    {
        $cell = self::scalar();
        $plain = ArraySnapshot::empty()->write('x', $cell);
        self::assertNotNull($plain);
        $referenced = $plain->withReferenceSlot('x', '$slot');
        self::assertNull($referenced->writeCandidates(['x'], $cell));
        self::assertNotNull($plain->writeCandidates(['x'], $cell));
        self::assertNull($plain->writeCandidates(range(0, TypeEnvironment::MAX_KEY_CANDIDATES), $cell));
        self::assertNotNull($plain->writeCandidates(range(0, TypeEnvironment::MAX_KEY_CANDIDATES - 1), $cell));
        self::assertNull($referenced->write('x', $cell));
        self::assertNull($referenced->writeUnknown($cell, true));
    }

    #[Test]
    public function unknownWriteRejectsNestedArrayEvenWithoutReferences(): void
    {
        $empty = ArraySnapshot::empty();
        $array = HeapCell::forArray($empty);
        self::assertNull($empty->writeUnknown($array, false));
        self::assertNotNull($empty->write('nested', $array));
        $open = $empty->writeUnknown(self::scalar(), false);
        self::assertNotNull($open);
        self::assertSame(ArrayKeyPresence::Optional, $open->presence('unseen'));
    }

    #[Test]
    public function trackedWriteRejectsMissingOldArrayAndNewArraySeparately(): void
    {
        $cell = self::scalar();
        $nested = HeapCell::forArray(ArraySnapshot::empty());
        $plain = ArraySnapshot::empty()->write('scalar', $cell);
        self::assertNotNull($plain);
        $plain = $plain->write('array', $nested);
        self::assertNotNull($plain);
        self::assertNull($plain->writeTrackedPath(['missing'], $cell));
        self::assertNull($plain->writeTrackedPath(['array'], $cell));
        self::assertNull($plain->writeTrackedPath(['scalar'], $nested));
        $updated = $plain->writeTrackedPath(['scalar'], self::scalar(Kind::String_));
        self::assertNotNull($updated);
        self::assertNotNull($actual = $updated->read('scalar'));
        self::assertTrue($actual->type->equivalent(AbstractType::of(Kind::String_)));
    }

    #[Test]
    public function objectAndArrayRefinementRetainTheirPointsSeparately(): void
    {
        $object = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'object'));
        $array = PointsToSet::region(new HeapRegion(HeapRegionKind::Array_, 'array'));
        foreach ([Kind::Object_, Kind::Array_] as $kind) {
            $points = $kind === Kind::Object_ ? $object : $array;
            $cell = new HeapCell(AbstractType::of($kind, Kind::Integer), $points->join(PointsToSet::nonHeap()));
            $shape = ArraySnapshot::empty()->write('x', $cell);
            self::assertNotNull($shape);
            $refined = $shape->refinePath(['x'], AbstractType::of($kind), false);
            self::assertNotNull($refined);
            self::assertNotNull($actual = $refined->read('x'));
            self::assertTrue($actual->points->equivalent($cell->points));
            $refined = $shape->refinePath(['x'], AbstractType::of(Kind::Integer), false);
            self::assertNotNull($refined);
            self::assertNotNull($actual = $refined->read('x'));
            self::assertTrue($actual->points->equivalent(PointsToSet::nonHeap()));
        }
    }

    #[Test]
    public function openKeyDomainAndExplicitAbsenceAffectEquivalence(): void
    {
        $empty = ArraySnapshot::empty();
        $integer = $empty->writeUnknown(self::scalar(), true);
        $mixed = $empty->writeUnknown(self::scalar(), false);
        self::assertNotNull($integer);
        self::assertNotNull($mixed);
        self::assertFalse($integer->equivalent($mixed));
        self::assertFalse($mixed->equivalent($integer));
        self::assertFalse($mixed->equivalent($mixed->withoutElement('x')));
        self::assertFalse($mixed->withoutElement('x')->equivalent($mixed->withoutElement('y')));
        self::assertTrue($mixed->equivalent($mixed));
    }

    #[Test]
    public function flatCellAndDepthBudgetsRejectOnlyOverflow(): void
    {
        $shape = ArraySnapshot::empty();
        for ($i = 0; $i < 128; ++$i) {
            $shape = $shape->write($i, self::scalar());
            self::assertNotNull($shape);
        }

        self::assertSame(128, $shape->treeCells());
        self::assertNotNull($shape->write(0, self::scalar(Kind::String_)));
        self::assertNull($shape->write(128, self::scalar()));
        $shape = ArraySnapshot::empty();
        for ($i = 1; $i < ArraySnapshot::MAX_DEPTH; ++$i) {
            $shape = ArraySnapshot::empty()->write('nested', HeapCell::forArray($shape));
            self::assertNotNull($shape);
        }

        self::assertSame(ArraySnapshot::MAX_DEPTH, $shape->depth());
        self::assertNull(ArraySnapshot::empty()->write('nested', HeapCell::forArray($shape)));
    }

    #[Test]
    public function unknownEscapeOperandsAndSaturationAreIndependent(): void
    {
        $state = EscapeState::empty();
        $known = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'owner'));
        $unknown = PointsToSet::unknown();
        self::assertFalse($state->link($known, $known)->isSaturated);
        self::assertTrue($state->link($known, $unknown)->isSaturated);
        self::assertTrue($state->link($unknown, $known)->isSaturated);
        self::assertTrue($state->invalidate()->link($known, $known)->isSaturated);
        self::assertTrue($state->expose($unknown)->isSaturated);
        self::assertTrue($state->invalidate()->expose($known)->isSaturated);
    }

    #[Test]
    public function saturationAndPendingRootBackingAreIndependent(): void
    {
        $empty = ArrayValueState::empty();
        self::assertFalse($empty->hasPendingBacking('$a'));
        self::assertTrue($empty->invalidate()->hasPendingBacking('$a'));
        $shared = $empty->markSharedCopy('$a', '$b');
        self::assertTrue($shared->hasPendingBacking('$a'));
        self::assertTrue($shared->hasPendingBacking('$b'));
        self::assertFalse($shared->hasPendingBacking('$c'));
        $points = PointsToState::empty();
        self::assertTrue($points->join($points->invalidate())->isSaturated);
        self::assertTrue($points->invalidate()->join($points)->isSaturated);
    }

    private static function scalar(Kind $kind = Kind::Integer): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
