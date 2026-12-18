<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayValueState;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ArraySnapshotTest extends TestCase
{
    #[Test]
    public function snapshotUpdatesAreImmutableAndNormalizeKeys(): void
    {
        $empty = ArraySnapshot::empty();
        $cell = self::cell();
        $value = $empty->write('1', $cell);
        self::assertNotNull($value);
        self::assertNull($empty->read(1));
        self::assertSame($cell, $value->read(1));
        self::assertNull($value->read('01'));
        $joined = $value->join($value);
        self::assertNotNull($joined);
        self::assertTrue($value->equivalent($joined));
        $optional = $empty->join($value);
        self::assertNotNull($optional);
        self::assertSame(ArrayKeyPresence::Optional, $optional->presence(1));
        self::assertNull($optional->read(1));
    }

    #[Test]
    public function snapshotCellLimit(): void
    {
        $value = ArraySnapshot::empty();
        $cell = self::cell();

        for ($i = 0; $i < 128; ++$i) {
            $value = $value->write($i, $cell);
            self::assertNotNull($value);
        }

        self::assertNotNull($value->write(0, $cell));
        self::assertNull($value->write(128, $cell));
    }

    #[Test]
    public function arrayStateLimitAndAbsorbingInvalidation(): void
    {
        $state = ArrayValueState::empty();
        $value = ArraySnapshot::empty();

        for ($i = 0; $i < 128; ++$i) {
            $state = $state->assign('$v' . $i, $value);
        }

        self::assertFalse($state->isSaturated);
        $saturated = $state->assign('$extra', $value);
        self::assertTrue($saturated->isSaturated);
        self::assertNull($saturated->valueOf('$v0'));
        self::assertSame($saturated, $saturated->assign('$v0', $value));
        self::assertTrue($state->join($saturated)->equivalent($saturated));
    }

    #[Test]
    public function referenceLayoutsAreCanonicalButDistinctSlotsDoNotJoin(): void
    {
        $base = ArraySnapshot::empty()->write(1, self::cell());
        self::assertNotNull($base);
        $base = $base->write('01', self::cell());
        self::assertNotNull($base);
        $left = $base->withReferenceSlot(1, '$r1')->withReferenceSlot('01', '$r2');
        $right = $base->withReferenceSlot('01', '$r2')->withReferenceSlot(1, '$r1');
        $other = $base->withReferenceSlot(1, '$r2')->withReferenceSlot('01', '$r1');
        self::assertSame($left->referenceSlots(), $right->referenceSlots());
        self::assertTrue($left->equivalent($right));
        self::assertNotNull($left->join($right));
        self::assertFalse($left->equivalent($other));
        self::assertNull($left->join($other));
    }

    #[Test]
    public function pendingBackingRelationIsTransitiveOnCopiesAndSeparateOnWrite(): void
    {
        $base = ArrayValueState::empty()->markSharedCopy('$b', '$a')->markSharedCopy('$c', '$b');
        self::assertTrue($base->mayShareBacking('$a', '$c'));
        $split = $base->separate('$b');
        self::assertFalse($split->mayShareBacking('$a', '$b'));
        self::assertTrue($split->mayShareBacking('$a', '$c'));
        self::assertFalse($split->separate('$c')->hasSharedCopies());
        self::assertTrue($split->join($base)->mayShareBacking('$b', '$c'));
        self::assertTrue($base->hasSharedCopies());
    }

    #[Test]
    public function pendingBackingJoinAndSaturation(): void
    {
        $left = ArrayValueState::empty()->markSharedCopy('$b', '$a');
        $right = ArrayValueState::empty()->markSharedCopy('$c', '$a');
        $joined = $left->join($right);
        self::assertTrue($joined->equivalent($right->join($left)));
        self::assertTrue($joined->mayShareBacking('$a', '$b'));
        self::assertTrue($joined->mayShareBacking('$a', '$c'));
        self::assertFalse($joined->mayShareBacking('$b', '$c'));

        $state = ArrayValueState::empty();

        for ($i = 0; $i < 46; ++$i) {
            $state = $state->markSharedCopy('$v' . $i, '$root');
        }

        self::assertTrue($state->isSaturated);
        self::assertSame($state, $state->separate('$root'));
    }

    #[Test]
    public function nestedSnapshotsAreImmutableAndBounded(): void
    {
        $child = ArraySnapshot::empty()->write(0, self::cell());
        self::assertNotNull($child);
        $parent = ArraySnapshot::empty()->write(0, HeapCell::forArray($child));
        self::assertNotNull($parent);
        self::assertSame(2, $parent->depth());
        self::assertSame(2, $parent->treeCells());
        $changed = $parent->writePath([0, 0], new HeapCell(AbstractType::of(Kind::False_), PointsToSet::nonHeap()));
        self::assertNotNull($changed);
        self::assertFalse($parent->equivalent($changed));
        self::assertNotNull($parent->join($changed));

        $tree = ArraySnapshot::empty();

        for ($i = 1; $i < ArraySnapshot::MAX_DEPTH; ++$i) {
            $tree = ArraySnapshot::empty()->write(0, HeapCell::forArray($tree));
            self::assertNotNull($tree);
        }

        self::assertNull(ArraySnapshot::empty()->write(0, HeapCell::forArray($tree)));
    }

    #[Test]
    public function nestedTreeCellBudgetCountsRepeatedSubarrays(): void
    {
        $child = ArraySnapshot::empty();

        for ($i = 0; $i < 128; ++$i) {
            $child = $child->write($i, self::cell());
            self::assertNotNull($child);
        }

        $parent = ArraySnapshot::empty();

        for ($i = 0; $i < 3; ++$i) {
            $parent = $parent->write($i, HeapCell::forArray($child));
            self::assertNotNull($parent);
        }

        self::assertSame(387, $parent->treeCells());
        self::assertNull($parent->write(3, HeapCell::forArray($child)));
    }

    #[Test]
    public function unifiedLayoutCanonicalAcrossDepths(): void
    {
        $child = ArraySnapshot::empty()->write(0, self::cell());
        self::assertNotNull($child);
        $root = ArraySnapshot::empty()->write(0, self::cell());
        self::assertNotNull($root);
        $root = $root->write(1, HeapCell::forArray($child));
        self::assertNotNull($root);
        $flat = $root->withReferenceSlot(0, '$r');
        $mixed = $flat->withPathReference(['1', '0'], '$s');
        self::assertNotNull($mixed);
        self::assertSame(['$r' => [0], '$s' => [1, 0]], $mixed->referencePaths());
        self::assertSame([0 => '$r'], $mixed->referenceSlots());
        self::assertSame(['$s' => [1, 0]], $mixed->nestedReferencePaths());
        $removed = $mixed->withoutPath([1]);
        self::assertNotNull($removed);
        self::assertSame(['$r' => [0]], $removed->referencePaths());
    }

    #[Test]
    public function subarrayProjectionPreservesSourceSlotsWithRelativePaths(): void
    {
        $child = ArraySnapshot::empty()->write(0, self::cell());
        self::assertNotNull($child);
        $root = ArraySnapshot::empty()->write(0, HeapCell::forArray($child));
        self::assertNotNull($root);
        $root = $root->write('00', HeapCell::forArray($child));
        self::assertNotNull($root);
        $root = $root->withPathReference([0, 0], '$r');
        self::assertNotNull($root);
        $root = $root->withPathReference(['00', 0], '$s');
        self::assertNotNull($root);
        $projected = $root->projectSubarray(['0']);
        self::assertNotNull($projected);
        self::assertSame(['$r' => [0]], $projected->referencePaths());
        self::assertSame(['$r' => [0, 0], '$s' => ['00', 0]], $root->referencePaths());
    }

    #[Test]
    public function joinRetainsValuesButLosesConflictingIterationOrder(): void
    {
        $left = ArraySnapshot::empty()->write(5, self::cell());
        $right = ArraySnapshot::empty()->write(2, self::cell());
        self::assertNotNull($left);
        self::assertNotNull($right);
        $left = $left->write(2, self::cell());
        $right = $right->write(5, self::cell());
        self::assertNotNull($left);
        self::assertNotNull($right);
        self::assertFalse($left->equivalent($right));
        $joined = $left->join($right);
        self::assertNotNull($joined);
        self::assertNull($joined->orderedCells());
        self::assertNotNull($joined->read(5));
        $updated = $joined->write(0, self::cell());
        self::assertNotNull($updated);
        self::assertNull($updated->orderedCells());
    }

    #[Test]
    public function shapeJoinPreservesRequiredOptionalAndAbsentKeys(): void
    {
        $left = ArraySnapshot::empty()->write(0, self::cell());
        self::assertNotNull($left);
        $right = $left->write('x', self::cell());
        self::assertNotNull($right);
        $joined = $left->join($right);
        self::assertNotNull($joined);
        self::assertSame(ArrayKeyPresence::Required, $joined->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $joined->presence('x'));
        self::assertSame(ArrayKeyPresence::Absent, $joined->presence('y'));
        self::assertNull($joined->read('x'));
        self::assertNotNull($joined->readIfPresent('x'));
        self::assertNull($joined->orderedCells());
        self::assertFalse($joined->equivalent($right));
        self::assertNotNull($reverse = $right->join($left));
        self::assertTrue($joined->equivalent($reverse));
        self::assertNotNull($again = $joined->join($left));
        self::assertTrue($joined->equivalent($again));
    }

    #[Test]
    public function shapeWritesPromoteOptionalAndUnsetMakesAbsent(): void
    {
        $empty = ArraySnapshot::empty();
        $full = $empty->write('1', self::cell());
        self::assertNotNull($full);
        $shape = $empty->join($full);
        self::assertNotNull($shape);
        $updated = $shape->write(1, self::cell());
        self::assertNotNull($updated);
        self::assertSame(ArrayKeyPresence::Required, $updated->presence('1'));
        self::assertNull($updated->orderedCells());
        self::assertSame(ArrayKeyPresence::Absent, $shape->withoutElement(1)->presence('1'));
        self::assertNull($shape->withPathReference([1], '$r'));
    }

    #[Test]
    public function shapeUnionRespectsCellBudget(): void
    {
        $left = ArraySnapshot::empty();
        $right = ArraySnapshot::empty();

        for ($i = 0; $i < 65; ++$i) {
            $left = $left->write($i, self::cell());
            $right = $right->write($i + 65, self::cell());
            self::assertNotNull($left);
            self::assertNotNull($right);
        }

        self::assertNull($left->join($right));
    }

    #[Test]
    public function openShapeExclusionSurvivesJoinAndExactWrite(): void
    {
        $shape = ArraySnapshot::empty()->writeUnknown(self::cell(), true);
        self::assertNotNull($shape);
        $absent = $shape->withoutElement(4);
        self::assertSame(ArrayKeyPresence::Absent, $absent->presence(4));
        self::assertNull($absent->readIfPresent(4));
        $joined = $absent->join(ArraySnapshot::empty());
        self::assertNotNull($joined);
        self::assertSame(ArrayKeyPresence::Absent, $joined->presence(4));
        $updated = $joined->write(4, self::cell());
        self::assertNotNull($updated);
        self::assertSame(ArrayKeyPresence::Required, $updated->presence(4));
        self::assertNull($updated->withPathReference([4], '$r'));
    }

    #[Test]
    public function unknownWriteReopensExcludedKeyAndJoinIsSymmetric(): void
    {
        $shape = ArraySnapshot::empty()->writeUnknown(self::cell(), false);
        self::assertNotNull($shape);
        $excluded = $shape->withoutElement(4)->withoutElement('name');
        $reopened = $excluded->writeUnknown(self::cell(), true);
        self::assertNotNull($reopened);
        self::assertSame(ArrayKeyPresence::Optional, $reopened->presence(4));
        self::assertSame(ArrayKeyPresence::Absent, $reopened->presence('name'));
        $left = $excluded->join($reopened);
        $right = $reopened->join($excluded);
        self::assertNotNull($left);
        self::assertNotNull($right);
        self::assertTrue($left->equivalent($right));
        self::assertSame(ArrayKeyPresence::Absent, $left->presence('name'));
    }

    private static function cell(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }
}
