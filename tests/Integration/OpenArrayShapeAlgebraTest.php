<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OpenArrayShapeAlgebraTest extends TestCase
{
    #[Test]
    public function integerWritesDoNotWidenStringTail(): void
    {
        $mixed = ArraySnapshot::empty()->writeUnknown(self::cell(Kind::String_), false);
        self::assertNotNull($mixed);
        $updated = $mixed->writeUnknown(self::cell(Kind::Integer), true);
        self::assertNotNull($updated);
        self::assertNotNull($integer = $updated->additionalCell(1));
        self::assertNotNull($numericString = $updated->additionalCell('1'));
        self::assertNotNull($string = $updated->additionalCell('01'));
        self::assertTrue($integer->type->equivalent(AbstractType::of(Kind::Integer, Kind::String_)));
        self::assertTrue($numericString->equivalent($integer));
        self::assertTrue($string->type->equivalent(AbstractType::of(Kind::String_)));
        self::assertSame(2, $updated->treeCells());
        self::assertNotNull($original = $mixed->additionalCell(1));
        self::assertTrue($original->type->equivalent(AbstractType::of(Kind::String_)));
    }

    #[Test]
    public function separateTailsSurviveProjectionRefinementAndRemoval(): void
    {
        $shape = ArraySnapshot::empty()->writeUnknown(self::cell(Kind::String_), false);
        self::assertNotNull($shape);
        $shape = $shape->writeUnknown(self::cell(Kind::Integer), true);
        self::assertNotNull($shape);
        $parent = ArraySnapshot::empty()->write('nested', HeapCell::forArray($shape));
        self::assertNotNull($parent);
        $projected = $parent->projectSubarray(['nested']);
        self::assertNotNull($projected);
        self::assertTrue($projected->equivalent($shape));
        self::assertTrue($projected->withoutReferences()->equivalent($shape));

        $removed = $shape->withoutElement('x');
        self::assertSame(ArrayKeyPresence::Absent, $removed->presence('x'));
        $updated = $removed->writeUnknown(self::cell(Kind::Float_), true);
        self::assertNotNull($updated);
        self::assertSame(ArrayKeyPresence::Absent, $updated->presence('x'));
        self::assertNotNull($string = $updated->additionalCell('y'));
        self::assertTrue($string->type->equivalent(AbstractType::of(Kind::String_)));
        $refined = $updated->refinePath([1], AbstractType::of(Kind::Integer), false);
        self::assertNotNull($refined);
        self::assertNotNull($value = $refined->read(1));
        self::assertTrue($value->type->equivalent(AbstractType::of(Kind::Integer)));
        self::assertNotNull($other = $refined->additionalCell(2));
        self::assertTrue($other->type->equivalent(AbstractType::of(Kind::Integer, Kind::String_, Kind::Float_)));
    }

    #[Test]
    public function finiteKeyProjectionMatchesPointwiseJoinOracle(): void
    {
        $empty = ArraySnapshot::empty();
        $integer = $empty->writeUnknown(self::cell(Kind::Integer), true);
        $mixed = $empty->writeUnknown(self::cell(Kind::String_), false);
        $explicit = $empty->write('x', self::cell(Kind::Float_));
        self::assertNotNull($integer);
        self::assertNotNull($mixed);
        self::assertNotNull($explicit);
        $values = [$empty, $integer, $mixed, $explicit, $mixed->withoutElement('x'), $integer->withoutElement(1)];
        foreach ($values as $a) {
            self::assertNotNull($same = $a->join($a));
            self::assertTrue($same->equivalent($a));
            foreach ($values as $b) {
                self::assertNotNull($ab = $a->join($b));
                self::assertNotNull($ba = $b->join($a));
                self::assertTrue($ab->equivalent($ba));
                foreach ([0, 1, '1', '01', 'x', 'y'] as $key) {
                    self::assertKeyJoin($a, $b, $ab, $key);
                }
                foreach ($values as $c) {
                    self::assertNotNull($bc = $b->join($c));
                    self::assertNotNull($left = $ab->join($c));
                    self::assertNotNull($right = $a->join($bc));
                    self::assertTrue($left->equivalent($right));
                }
            }
        }
    }

    #[Test]
    public function escapeFactsFromBothTailCategoriesAreRetained(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $first = new HeapCell(AbstractType::exactObject('A'), PointsToSet::region($a));
        $second = new HeapCell(AbstractType::exactObject('B'), PointsToSet::region($b));
        $shape = ArraySnapshot::empty()->writeUnknown($first, false);
        self::assertNotNull($shape);
        $shape = $shape->writeUnknown($second, true);
        self::assertNotNull($shape);
        $expected = PointsToSet::nonHeap()->join(PointsToSet::region($a))->join(PointsToSet::region($b));
        self::assertTrue($shape->containedPoints()->equivalent($expected));
        self::assertNotNull($text = $shape->additionalCell('x'));
        self::assertTrue($text->points->equivalent(PointsToSet::region($a)));
    }

    private static function assertKeyJoin(ArraySnapshot $a, ArraySnapshot $b, ArraySnapshot $joined, int|string $key): void
    {
        $left = $a->readIfPresent($key);
        $right = $b->readIfPresent($key);
        $actual = $joined->readIfPresent($key);
        $expected = $left === null ? $right : ($right === null ? $left : $left->join($right));
        if ($expected === null) {
            self::assertNull($actual);
            self::assertSame(ArrayKeyPresence::Absent, $joined->presence($key));

            return;
        }

        self::assertNotNull($actual);
        self::assertTrue($actual->equivalent($expected));
        $required = $a->presence($key) === ArrayKeyPresence::Required && $b->presence($key) === ArrayKeyPresence::Required;
        self::assertSame($required ? ArrayKeyPresence::Required : ArrayKeyPresence::Optional, $joined->presence($key));
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
