<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EscapeStateCertificationTest extends TestCase
{
    #[Test]
    public function escapesAreCanonicalListsAcrossDifferentInsertionOrders(): void
    {
        $a = self::region('a');
        $b = self::region('b');
        $c = self::region('c');
        $state = EscapeState::empty()
            ->expose(PointsToSet::region($c))
            ->link(PointsToSet::region($c), PointsToSet::region($b))
            ->link(PointsToSet::region($b), PointsToSet::region($a))
            ->link(PointsToSet::region($a), PointsToSet::region($c));
        self::assertSame([$a, $b, $c], $state->escapedRegions());
        self::assertTrue($state->mayEscape($a));
        self::assertFalse($state->mayEscape(self::region('d')));
    }

    #[Test]
    public function equivalenceDistinguishesContainmentTargets(): void
    {
        $owner = PointsToSet::region(self::region('owner'));
        $a = EscapeState::empty()->link($owner, PointsToSet::region(self::region('a')));
        $b = EscapeState::empty()->link($owner, PointsToSet::region(self::region('b')));
        self::assertTrue($a->equivalent($a));
        self::assertFalse($a->equivalent($b));
        self::assertFalse($b->equivalent($a));
    }

    #[Test]
    public function edgeBudgetAccumulatesAcrossOwners(): void
    {
        $targets = PointsToSet::region(self::region('target0'));
        for ($i = 1; $i < 32; ++$i) {
            $targets = $targets->join(PointsToSet::region(self::region('target' . $i)));
        }
        $state = EscapeState::empty();
        for ($i = 0; $i < 32; ++$i) {
            $state = $state->link(PointsToSet::region(self::region('owner' . $i)), $targets);
        }
        self::assertFalse($state->isSaturated);
        $overflow = $state->link(PointsToSet::region(self::region('extra')), PointsToSet::region(self::region('target0')));
        self::assertTrue($overflow->isSaturated);
        self::assertNull($overflow->escapedRegions());
        self::assertTrue($overflow->mayEscape(self::region('unknown')));
        self::assertFalse($state->isSaturated);
    }

    private static function region(string $site): HeapRegion
    {
        return new HeapRegion(HeapRegionKind::Object_, $site);
    }
}
