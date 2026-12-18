<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractDomainCertificationTest extends TestCase
{
    #[Test]
    public function typeLatticeLawsAcrossExactAndUnrestrictedObjects(): void
    {
        $values = [
            AbstractType::bottom(), AbstractType::unknown(),
            AbstractType::of(Kind::Integer), AbstractType::of(Kind::String_, Kind::Null_),
            AbstractType::of(Kind::Object_), AbstractType::exactObject('A'),
            AbstractType::exactObject('B'), AbstractType::exactObject('A')->join(AbstractType::of(Kind::Integer)),
        ];

        foreach ($values as $a) {
            self::assertTrue($a->join($a)->equivalent($a));
            self::assertTrue($a->meet($a)->equivalent($a));
            self::assertTrue($a->join(AbstractType::bottom())->equivalent($a));
            self::assertTrue($a->meet(AbstractType::unknown())->equivalent($a));
            foreach ($values as $b) {
                self::assertTrue($a->join($b)->equivalent($b->join($a)));
                self::assertTrue($a->meet($b)->equivalent($b->meet($a)));
                self::assertTrue($a->join($a->meet($b))->equivalent($a));
                self::assertTrue($a->meet($a->join($b))->equivalent($a));
                self::assertTrue($a->isSubtypeOf($a->join($b)));
                self::assertTrue($a->meet($b)->isSubtypeOf($a));
                foreach ($values as $c) {
                    self::assertTrue($a->join($b)->join($c)->equivalent($a->join($b->join($c))));
                    self::assertTrue($a->meet($b)->meet($c)->equivalent($a->meet($b->meet($c))));
                }
            }
        }
    }

    #[Test]
    public function pointsToJoinLawsAndSaturation(): void
    {
        $a = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'a'));
        $b = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'b'));
        $values = [$a, $b, $a->join($b), PointsToSet::nonHeap(), PointsToSet::unknown()];
        foreach ($values as $left) {
            self::assertTrue($left->join($left)->equivalent($left));
            foreach ($values as $right) {
                self::assertTrue($left->join($right)->equivalent($right->join($left)));
                foreach ($values as $third) {
                    self::assertTrue($left->join($right)->join($third)->equivalent($left->join($right->join($third))));
                }
            }
        }

        $bounded = PointsToSet::nonHeap();
        for ($i = 0; $i < 32; ++$i) {
            $bounded = $bounded->join(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, (string) $i)));
        }
        self::assertFalse($bounded->isUnknown);
        self::assertCount(32, $bounded->regions());
        self::assertTrue($bounded->join($a)->isUnknown);
        self::assertNull($bounded->singletonRegion());
    }
}
