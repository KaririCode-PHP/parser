<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractHeap;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EscapeStateTest extends TestCase
{
    #[Test]
    public function initiallyLocalRegionsRemainLocal(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $state = EscapeState::empty()->link(PointsToSet::region($a), PointsToSet::region($b));

        self::assertSame([], $state->escapedRegions());
        self::assertFalse($state->mayEscape($a));
        self::assertFalse($state->mayEscape($b));
    }

    #[Test]
    public function exposureTraversesReferencesAndTerminatesOnCycles(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $c = self::region('c');
        $initial = EscapeState::empty()
            ->link(PointsToSet::region($a), PointsToSet::region($b))
            ->link(PointsToSet::region($b), PointsToSet::region($c))
            ->link(PointsToSet::region($c), PointsToSet::region($a));

        $escaped = $initial->expose(PointsToSet::region($a));
        self::assertFalse($initial->mayEscape($a));
        self::assertTrue($escaped->mayEscape($a));
        self::assertTrue($escaped->mayEscape($b));
        self::assertTrue($escaped->mayEscape($c));
        self::assertFalse($escaped->mayEscape(self::region('unrelated')));
        self::assertCount(3, $escaped->escapedRegions() ?? []);
    }

    #[Test]
    public function linkAfterExposurePropagatesEscape(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $c = self::region('c');
        $state = EscapeState::empty()->expose(PointsToSet::region($a));
        $linked = $state->link(PointsToSet::region($a), PointsToSet::region($b)->join(PointsToSet::region($c)));

        self::assertFalse($state->mayEscape($b));
        self::assertTrue($linked->mayEscape($b));
        self::assertTrue($linked->mayEscape($c));
    }

    #[Test]
    public function exposureDoesNotPropagateBackward(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $state = EscapeState::empty()
            ->link(PointsToSet::region($a), PointsToSet::region($b))
            ->expose(PointsToSet::region($b));

        self::assertTrue($state->mayEscape($b));
        self::assertFalse($state->mayEscape($a));
    }

    #[Test]
    public function joinCombinesRootsAndEdgesAcrossBranches(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $c = self::region('c');
        $left = EscapeState::empty()->expose(PointsToSet::region($a));
        $right = EscapeState::empty()->link(PointsToSet::region($a), PointsToSet::region($b));
        $third = EscapeState::empty()->link(PointsToSet::region($b), PointsToSet::region($c));
        $joined = $left->join($right)->join($third);

        self::assertTrue($joined->mayEscape($c));
        self::assertTrue($left->join($right)->equivalent($right->join($left)));
        self::assertTrue($joined->equivalent($left->join($right->join($third))));
        self::assertTrue($joined->join($joined)->equivalent($joined));
        self::assertFalse($left->equivalent($joined));
    }

    #[Test]
    public function nonHeapValuesDoNotCreateEscapes(): void
    {
        $initial = EscapeState::empty();
        $state = $initial->expose(PointsToSet::nonHeap())
            ->link(PointsToSet::region(self::region('a')), PointsToSet::nonHeap());

        self::assertTrue($state->equivalent($initial));
    }

    #[Test]
    public function unknownExposureAndContainmentSaturate(): void
    {
        $a = PointsToSet::region(self::region('a'));
        $unknown = PointsToSet::unknown();
        $initial = EscapeState::empty();

        foreach ([$initial->expose($unknown), $initial->link($unknown, $a), $initial->link($a, $unknown)] as $state) {
            self::assertTrue($state->isSaturated);
            self::assertTrue($state->mayEscape(self::region('untracked')));
            self::assertNull($state->escapedRegions());
            self::assertTrue($state->join($initial)->equivalent($state));
            self::assertSame($state, $state->link($a, $a));
        }
    }

    #[Test]
    public function selectiveHeapInvalidationIncludesTransitiveEscapes(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $c = self::region('c');
        $heap = AbstractHeap::empty();
        $int = AbstractType::of(Kind::Integer);

        foreach ([$a, $b, $c] as $region) {
            $heap = $heap->write(location: MemoryLocation::property($region, 'x'), type: $int, singleton: true);
        }

        $state = EscapeState::empty()
            ->link(PointsToSet::region($a), PointsToSet::region($b))
            ->expose(PointsToSet::region($a));
        $updated = $state->invalidateEscapedHeap($heap);
        self::assertTrue($updated->read(MemoryLocation::property($a, 'x'))->isUnknown());
        self::assertTrue($updated->read(MemoryLocation::property($b, 'x'))->isUnknown());
        self::assertTrue($updated->read(MemoryLocation::property($c, 'x'))->equivalent($int));
        self::assertTrue($heap->read(MemoryLocation::property($a, 'x'))->equivalent($int));
        self::assertTrue($state->invalidate()->invalidateEscapedHeap($heap)->isSaturated);
    }

    #[Test]
    public function rootBudgetSaturatesAtBoundary(): void
    {
        $state = EscapeState::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $state = $state->expose(PointsToSet::region(self::region((string) $i)));
        }

        self::assertFalse($state->isSaturated);
        self::assertTrue($state->expose(PointsToSet::region(self::region('extra')))->isSaturated);
    }

    #[Test]
    public function edgeBudgetSaturatesAtBoundary(): void
    {
        $owner = PointsToSet::region(self::region('owner'));
        $state = EscapeState::empty();

        for ($i = 0; $i < 1024; ++$i) {
            $state = $state->link($owner, PointsToSet::region(self::region((string) $i)));
        }

        self::assertFalse($state->isSaturated);
        self::assertTrue($state->link($owner, PointsToSet::region(self::region('extra')))->isSaturated);
    }

    #[Test]
    public function joinSaturatesWhenCombinedEdgesExceedLimit(): void
    {
        $owner = PointsToSet::region(self::region('owner'));
        $left = EscapeState::empty();
        $right = EscapeState::empty();

        for ($i = 0; $i < 513; ++$i) {
            $left = $left->link($owner, PointsToSet::region(self::region('l' . $i)));
            $right = $right->link($owner, PointsToSet::region(self::region('r' . $i)));
        }

        self::assertTrue($left->join($right)->isSaturated);
        self::assertTrue($right->join($left)->isSaturated);
    }

    private static function region(string $site): HeapRegion
    {
        return new HeapRegion(HeapRegionKind::Object_, $site);
    }
}
