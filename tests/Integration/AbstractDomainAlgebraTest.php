<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractDomainAlgebraTest extends TestCase
{
    #[Test]
    public function typeLatticeLawsAndOrder(): void
    {
        $top = AbstractType::unknown();
        $bottom = AbstractType::bottom();
        $a = AbstractType::exactObject('A');
        $b = AbstractType::exactObject('B');
        $int = AbstractType::of(Kind::Integer);
        $values = [$top, $bottom, $a, $b, $a->join($b), $int, $int->join($a), AbstractType::of(Kind::Object_), AbstractType::of(Kind::Null_, Kind::String_), AbstractType::of(Kind::True_, Kind::False_)];

        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            self::assertTrue($x->meet($x)->equivalent($x));
            self::assertTrue($x->join($bottom)->equivalent($x));
            self::assertTrue($x->meet($top)->equivalent($x));
            self::assertTrue($x->meet($bottom)->isBottom());
            self::assertTrue($x->join($top)->isUnknown());
            self::assertTrue($x->isSubtypeOf($x));

            foreach ($values as $y) {
                $join = $x->join($y);
                $meet = $x->meet($y);
                self::assertTrue($join->equivalent($y->join($x)));
                self::assertTrue($meet->equivalent($y->meet($x)));
                self::assertTrue($x->join($meet)->equivalent($x));
                self::assertTrue($x->meet($join)->equivalent($x));
                self::assertTrue($x->isSubtypeOf($join));
                self::assertTrue($meet->isSubtypeOf($x));
                self::assertSame($x->isSubtypeOf($y) && $y->isSubtypeOf($x), $x->equivalent($y));

                foreach ($values as $z) {
                    self::assertTrue($join->join($z)->equivalent($x->join($y->join($z))));
                    self::assertTrue($meet->meet($z)->equivalent($x->meet($y->meet($z))));
                    self::assertTrue($x->meet($y->join($z))->equivalent($meet->join($x->meet($z))));

                    if ($x->isSubtypeOf($y)) {
                        self::assertTrue($x->join($z)->isSubtypeOf($y->join($z)));
                        self::assertTrue($x->meet($z)->isSubtypeOf($y->meet($z)));
                    }
                }
            }
        }
    }

    #[Test]
    public function runtimeCategoriesAndExactClassCanonicalization(): void
    {
        $seen = 0;
        foreach (Kind::cases() as $kind) {
            self::assertSame(0, $seen & $kind->bit());
            $seen |= $kind->bit();
            foreach (Kind::cases() as $other) {
                self::assertSame($kind === $other, AbstractType::of($kind)->contains($other));
            }
        }

        self::assertSame(511, $seen);
        self::assertTrue(AbstractType::of(...Kind::cases())->isUnknown());
        self::assertSame('app\\service', AbstractType::exactObject('\\APP\\Service')->exactClass());
        self::assertTrue(AbstractType::exactObject('A')->meet(AbstractType::exactObject('B'))->isBottom());
        self::assertSame(['a', 'b'], AbstractType::exactObject('B')->join(AbstractType::exactObject('A'))->exactClasses());
    }

    #[Test]
    public function aliasJoinPreservesMayAndMustFacts(): void
    {
        $empty = LocalAliasRelations::empty();
        $ab = $empty->bind('$a', '$b');
        $bc = $empty->bind('$b', '$c');
        $abc = $ab->bind('$c', '$b');
        $values = [$empty, $ab, $bc, $abc, $ab->join($bc), $abc->detach('$b')];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            foreach ($values as $y) {
                $joined = $x->join($y);
                self::assertTrue($joined->equivalent($y->join($x)));
                self::assertAliasJoinFacts(x: $x, y: $y, joined: $joined);
                foreach ($values as $z) {
                    self::assertTrue($joined->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }
    }

    private static function assertAliasJoinFacts(LocalAliasRelations $x, LocalAliasRelations $y, LocalAliasRelations $joined): void
    {
        foreach (['$a', '$b', '$c'] as $left) {
            foreach (['$a', '$b', '$c'] as $right) {
                self::assertSame($x->mayAlias($left, $right) || $y->mayAlias($left, $right), $joined->mayAlias($left, $right));
                self::assertSame($x->mustAlias($left, $right) && $y->mustAlias($left, $right), $joined->mustAlias($left, $right));
                self::assertSame($joined->mayAlias($left, $right), $joined->mayAlias($right, $left));
                self::assertTrue(!$joined->mustAlias($left, $right) || $joined->mayAlias($left, $right));
            }
        }
    }

    #[Test]
    public function environmentJoinAndQuarantineLaws(): void
    {
        $empty = TypeEnvironment::empty();
        $int = AbstractType::of(Kind::Integer);
        $string = AbstractType::of(Kind::String_);
        $a = $empty->assign(variable: '$a', type: $int, keys: [1]);
        $b = $empty->assign(variable: '$a', type: $int, keys: [2]);
        $c = $empty->assign('$a', $string);
        $values = [$empty, $a, $b, $c, $a->bindReference('$b', '$a'), $a->join($b), $empty->quarantine()];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            self::assertTrue($x->join($empty->quarantine())->isQuarantined());
            foreach ($values as $y) {
                $joined = $x->join($y);
                self::assertTrue($joined->equivalent($y->join($x)));
                foreach (['$a', '$b'] as $name) {
                    self::assertTrue($x->typeOf($name)->isSubtypeOf($joined->typeOf($name)));
                    self::assertTrue($y->typeOf($name)->isSubtypeOf($joined->typeOf($name)));
                }
                foreach ($values as $z) {
                    self::assertTrue($joined->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }
        self::assertSame([1, 2], $a->join($b)->keyCandidates('$a'));
        self::assertNull($a->join($c)->keyCandidates('$a'));
        self::assertNull($a->narrow('$a', $string));
        self::assertSame([1], $a->keyCandidates('$a'));
    }

    #[Test]
    public function pointsToJoinAndCapacityWidening(): void
    {
        $a = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'a'));
        $b = PointsToSet::region(new HeapRegion(HeapRegionKind::Array_, 'b'));
        $values = [$a, $b, $a->join($b), PointsToSet::nonHeap(), $a->join(PointsToSet::nonHeap()), PointsToSet::unknown()];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            self::assertTrue($x->join(PointsToSet::unknown())->isUnknown);
            foreach ($values as $y) {
                self::assertTrue($x->join($y)->equivalent($y->join($x)));
                foreach ($values as $z) {
                    self::assertTrue($x->join($y)->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }

        $bounded = PointsToSet::nonHeap();
        for ($i = 0; $i < 32; ++$i) {
            $bounded = $bounded->join(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'site' . $i)));
            self::assertFalse($bounded->isUnknown);
        }
        self::assertCount(32, $bounded->regions());
        $overflow = PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'overflow'));
        self::assertTrue($bounded->join($overflow)->isUnknown);
        self::assertTrue($overflow->join($bounded)->isUnknown);
    }

    #[Test]
    public function allocationMultiplicityIsAnOrderedSaturatingDomain(): void
    {
        $cases = AllocationMultiplicity::cases();
        foreach ($cases as $i => $x) {
            self::assertSame($cases[min(2, $i + 1)], $x->increment());
            foreach ($cases as $j => $y) {
                self::assertSame($cases[max($i, $j)], $x->join($y));
                foreach ($cases as $z) {
                    self::assertSame($x->join($y)->join($z), $x->join($y->join($z)));
                }
            }
        }
    }
}
