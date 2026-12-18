<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceCellState;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReferenceBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function bindingPreservesFactsAndSaturation(): void
    {
        $a = ReferenceSlot::local('$a');
        $b = ReferenceSlot::local('$b');
        $cell = new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $initial = ReferenceCellState::empty()->write($a, $cell);
        $bound = $initial->bind($b, $a);
        self::assertTrue($cell->equivalent($bound->read($b)));
        self::assertTrue($bound->mustAlias($a, $b));
        self::assertFalse($initial->mustAlias($a, $b));
        $saturated = $initial->invalidate();
        self::assertTrue($saturated->bind($b, $a)->isSaturated);
        self::assertTrue($saturated->bind($a, $a)->isSaturated);
    }

    #[Test]
    public function equivalenceIncludesRelationsAndDistinctFacts(): void
    {
        $a = ReferenceSlot::local('$a');
        $b = ReferenceSlot::local('$b');
        $empty = ReferenceCellState::empty();
        self::assertFalse($empty->equivalent($empty->invalidate()));
        self::assertFalse($empty->equivalent($empty->bind($a, $b)));
        $integer = new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $string = new HeapCell(AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        $left = $empty->write($a, $integer);
        self::assertTrue($left->equivalent($empty->write($a, $integer)));
        self::assertFalse($left->equivalent($empty->write($a, $string)));
        self::assertFalse($left->equivalent($empty->write($b, $integer)));
    }

    #[Test]
    public function exactAliasPairBudget(): void
    {
        $state = ReferenceCellState::empty();
        $anchor = ReferenceSlot::local('$anchor');
        // 45 slots in one group give 990 unordered pairs.
        for ($i = 0; $i < 44; ++$i) {
            $state = $state->bind(ReferenceSlot::local('$group' . $i), $anchor);
        }
        for ($i = 0; $i < 34; ++$i) {
            $state = $state->bind(ReferenceSlot::local('$left' . $i), ReferenceSlot::local('$right' . $i));
        }
        self::assertFalse($state->isSaturated);
        self::assertTrue($state->bind(ReferenceSlot::local('$extra'), ReferenceSlot::local('$other'))->isSaturated);
    }

    #[Test]
    public function nestedReferenceKeysRespectNativeKeyNormalization(): void
    {
        self::assertSame(ReferenceSlot::arrayPathStorageName('$a', [1, 'x']), ReferenceSlot::arrayPathStorageName('$a', ['1', 'x']));
        self::assertFalse(ReferenceSlot::arrayPathStorageName('$a', [1, 'x']) === ReferenceSlot::arrayPathStorageName('$a', ['01', 'x']));
        self::assertFalse(ReferenceSlot::arrayPathStorageName('$a', [1, 'x']) === ReferenceSlot::arrayBackingName('$a', [1, 'x']));
        self::assertSame(ReferenceSlot::arrayBackingName('$a', [1, 'x']), ReferenceSlot::arrayBackingName('$a', ['1', 'x']));
        self::assertSame(ReferenceSlot::arrayStorageName('$a', 1), ReferenceSlot::arrayPathStorageName('$a', ['1']));
    }
}
