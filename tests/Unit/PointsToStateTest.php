<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AllocationMultiplicity as Multiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\PointsToState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PointsToStateTest extends TestCase
{
    #[Test]
    public function unknownNonHeapAndSingletonAreDistinct(): void
    {
        $region = self::objectRegion('a');
        $unknown = PointsToSet::unknown();
        $scalar = PointsToSet::nonHeap();
        $object = PointsToSet::region($region);

        self::assertTrue($unknown->isUnknown);
        self::assertFalse($scalar->isUnknown);
        self::assertTrue($scalar->mayBeNonHeap);
        self::assertFalse($object->mayBeNonHeap);
        self::assertNull($unknown->singletonRegion());
        self::assertNull($scalar->singletonRegion());
        self::assertSame($region, $object->singletonRegion());
        self::assertNull($object->join($scalar)->singletonRegion());
        self::assertTrue($object->join($unknown)->equivalent($unknown));
    }

    #[Test]
    public function regionIdentityAndSetJoinLaws(): void
    {
        $a = PointsToSet::region(self::objectRegion('a'));
        $b = PointsToSet::region(self::objectRegion('b'));
        $c = PointsToSet::nonHeap();

        self::assertTrue($a->equivalent(PointsToSet::region(self::objectRegion('a'))));
        self::assertTrue($a->join($a)->equivalent($a));
        self::assertTrue($a->join($b)->equivalent($b->join($a)));
        self::assertTrue($a->join($b)->join($c)->equivalent($a->join($b->join($c))));
        self::assertCount(2, $a->join($b)->regions());
        self::assertNull($a->join($b)->singletonRegion());
    }

    #[Test]
    public function targetLimitWidensToUnknown(): void
    {
        $set = PointsToSet::nonHeap();

        for ($i = 0; $i < 32; ++$i) {
            $set = $set->join(PointsToSet::region(self::objectRegion((string) $i)));
        }

        self::assertFalse($set->isUnknown);
        self::assertCount(32, $set->regions());
        self::assertTrue($set->join(PointsToSet::region(self::objectRegion('extra')))->isUnknown);
    }

    #[Test]
    public function allocationAndCopyPreserveSingletonCandidate(): void
    {
        $region = self::objectRegion('a');
        $initial = PointsToState::empty();
        $allocated = $initial->allocate('$a', $region);
        $copied = $allocated->assign('$b', $allocated->pointsTo('$a'));

        self::assertSame(Multiplicity::None, $initial->multiplicity($region));
        self::assertTrue($initial->pointsTo('$a')->isUnknown);
        self::assertSame(Multiplicity::AtMostOne, $copied->multiplicity($region));
        self::assertSame($region, $copied->uniqueObjectRegion('$a'));
        self::assertSame($region, $copied->uniqueObjectRegion('$b'));
    }

    #[Test]
    public function alternativeBranchesDoNotSumAllocationCounts(): void
    {
        $region = self::objectRegion('a');
        $initial = PointsToState::empty();
        $left = $initial->allocate('$a', $region);
        $right = $initial->allocate('$a', self::objectRegion('a'));
        $joined = $left->join($right);

        self::assertSame(Multiplicity::AtMostOne, $joined->multiplicity($region));
        self::assertTrue($joined->equivalent($left));
        self::assertNotNull($joined->uniqueObjectRegion('$a'));
        self::assertTrue($initial->join($left)->pointsTo('$a')->isUnknown);
    }

    #[Test]
    public function repeatedAllocationAndBackEdgeLoseSingletonProof(): void
    {
        $region = self::objectRegion('loop');
        $initial = PointsToState::empty();
        $first = $initial->allocate('$a', $region);
        $header = $initial->join($first);
        $second = $header->allocate('$a', $region);

        self::assertSame(Multiplicity::Many, $second->multiplicity($region));
        self::assertNull($second->uniqueObjectRegion('$a'));
        $fixed = $header->join($second);
        self::assertTrue($fixed->join($fixed->allocate('$a', $region))->equivalent($fixed));
    }

    #[Test]
    public function distinctTargetsAndScalarAlternativePreventSingleton(): void
    {
        $a = self::objectRegion('a');
        $b = self::objectRegion('b');
        $initial = PointsToState::empty();
        $left = $initial->allocate('$x', $a);
        $right = $initial->allocate('$x', $b);

        self::assertCount(2, $left->join($right)->pointsTo('$x')->regions());
        self::assertNull($left->join($right)->uniqueObjectRegion('$x'));
        self::assertNull($left->join($initial->assign('$x', PointsToSet::nonHeap()))->uniqueObjectRegion('$x'));
    }

    #[Test]
    public function definiteAliasesReceiveStrongUpdates(): void
    {
        $region = self::objectRegion('a');
        $aliases = LocalAliasRelations::empty()->bind('$b', '$a');
        $state = PointsToState::empty()->allocate(variable: '$a', region: $region, aliases: $aliases);

        self::assertSame($region, $state->uniqueObjectRegion('$b'));
        $updated = $state->assign(variable: '$b', value: PointsToSet::nonHeap(), aliases: $aliases);
        self::assertTrue($updated->pointsTo('$a')->equivalent(PointsToSet::nonHeap()));
        self::assertSame(Multiplicity::AtMostOne, $updated->multiplicity($region));
    }

    #[Test]
    public function possibleAliasesReceiveWeakUpdates(): void
    {
        $a = self::objectRegion('a');
        $b = self::objectRegion('b');
        $independent = LocalAliasRelations::empty();
        $aliases = $independent->join($independent->bind('$b', '$a'));
        $state = PointsToState::empty()->allocate('$a', $a)->allocate('$b', $b);
        $updated = $state->assign(variable: '$b', value: $state->pointsTo('$b'), aliases: $aliases);

        self::assertCount(2, $updated->pointsTo('$a')->regions());
        self::assertNull($updated->uniqueObjectRegion('$a'));
        self::assertSame($b, $updated->uniqueObjectRegion('$b'));
    }

    #[Test]
    public function arrayAndUnrecordedRegionsCannotCertifyObjectSingleton(): void
    {
        $array = new HeapRegion(HeapRegionKind::Array_, 'a');
        $object = self::objectRegion('a');
        $state = PointsToState::empty()->allocate('$a', $array)->assign('$b', PointsToSet::region($object));

        self::assertNull($state->uniqueObjectRegion('$a'));
        self::assertNull($state->uniqueObjectRegion('$b'));
    }

    #[Test]
    public function saturationIsAbsorbingAndLosesCardinalityProof(): void
    {
        $region = self::objectRegion('a');
        $state = PointsToState::empty()->allocate('$a', $region);

        for ($i = 0; $i < 1023; ++$i) {
            $state = $state->allocate('$a', self::objectRegion((string) $i));
        }

        self::assertFalse($state->isSaturated);
        $saturated = $state->allocate('$a', self::objectRegion('extra'));

        self::assertTrue($saturated->isSaturated);
        self::assertTrue($saturated->pointsTo('$a')->isUnknown);
        self::assertSame(Multiplicity::Many, $saturated->multiplicity($region));
        self::assertNull($saturated->uniqueObjectRegion('$a'));
        self::assertSame($saturated, $saturated->allocate('$a', $region));
        self::assertTrue($state->join($saturated)->equivalent($saturated));
    }

    #[Test]
    public function bindingBudgetAndExplicitInvalidation(): void
    {
        $state = PointsToState::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $state = $state->assign('$v' . $i, PointsToSet::nonHeap());
        }

        self::assertFalse($state->isSaturated);
        self::assertTrue($state->assign('$extra', PointsToSet::nonHeap())->isSaturated);
        self::assertTrue($state->invalidate()->isSaturated);
        self::assertFalse($state->equivalent($state->invalidate()));
    }

    private static function objectRegion(string $site): HeapRegion
    {
        return new HeapRegion(HeapRegionKind::Object_, $site);
    }
}
