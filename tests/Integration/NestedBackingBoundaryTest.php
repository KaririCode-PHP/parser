<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayValueState;
use KaririCode\Parser\Core\Semantic\NestedArrayBacking;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NestedBackingBoundaryTest extends TestCase
{
    #[Test]
    public function separationDischargesOnlyStrictAncestorsOfWrittenPath(): void
    {
        $paths = [
            'root' => ['top'],
            'parent' => ['top', 'leaf'],
            'child' => ['top', 'leaf', 'deep'],
            'sibling' => ['other', 'leaf'],
        ];
        $before = NestedArrayBacking::empty()->share('$b', '$a', $paths);
        self::assertSame(4, $before->pairCount());
        self::assertTrue($before->hasPendingRoot('$a'));
        self::assertTrue($before->hasPendingLeaf('$a', ['top', 'leaf']));
        self::assertTrue($before->hasPendingLeaf('$a', ['top', 'leaf', 'deep']));
        $after = $before->separate('$b', ['top', 'leaf']);
        self::assertSame(2, $after->pairCount());
        foreach (['$a', '$b'] as $owner) {
            self::assertFalse($after->hasPendingRoot($owner));
            self::assertFalse($after->hasPendingLeaf($owner, ['top', 'leaf']));
            self::assertTrue($after->hasPendingLeaf($owner, ['top', 'leaf', 'deep']));
            self::assertTrue($after->hasPendingLeaf($owner, ['other', 'leaf']));
        }
        self::assertTrue($before->hasPendingRoot('$b'));
        self::assertTrue($after->separate('$b', ['top', 'leaf'])->equivalent($after));
    }

    #[Test]
    public function transitiveCopyGroupRetainsSharingBetweenOtherOwners(): void
    {
        $paths = ['reference' => ['nested', 'x']];
        $two = NestedArrayBacking::empty()->share('$b', '$a', $paths);
        $three = $two->share('$c', '$b', $paths);
        self::assertSame(3, $three->pairCount());
        $a = ReferenceSlot::arrayBackingName('$a', ['nested']);
        $b = ReferenceSlot::arrayBackingName('$b', ['nested']);
        $c = ReferenceSlot::arrayBackingName('$c', ['nested']);
        self::assertTrue($three->mayShareParents([$a], [$c]));
        self::assertTrue($three->mayShareParents([$c], [$a]));
        $separated = $three->separate('$b', ['nested', 'x']);
        self::assertSame(1, $separated->pairCount());
        self::assertTrue($separated->mayShareParents([$a], [$c]));
        self::assertFalse($separated->mayShareParents([$a], [$b]));
        self::assertFalse($separated->mayShareParents([$b], [$c]));
        self::assertFalse($separated->hasPendingLeaf('$b', ['nested', 'x']));
        self::assertTrue($separated->hasPendingLeaf('$a', ['nested', 'x']));
        self::assertTrue($separated->hasPendingLeaf('$c', ['nested', 'x']));
    }

    #[Test]
    public function joinRetainsPossibleSharingWithoutInventingTransitiveEdges(): void
    {
        $paths = ['slot' => ['nested', 'x']];
        $left = NestedArrayBacking::empty()->share('$b', '$a', $paths);
        $right = NestedArrayBacking::empty()->share('$c', '$b', $paths);
        $joined = $left->join($right);
        $a = ReferenceSlot::arrayBackingName('$a', ['nested']);
        $b = ReferenceSlot::arrayBackingName('$b', ['nested']);
        $c = ReferenceSlot::arrayBackingName('$c', ['nested']);
        self::assertSame(2, $joined->pairCount());
        self::assertTrue($joined->mayShareParents([$a], [$b]));
        self::assertTrue($joined->mayShareParents([$b], [$c]));
        self::assertFalse($joined->mayShareParents([$a], [$c]));
        self::assertTrue($joined->equivalent($right->join($left)));
        self::assertTrue($joined->join($joined)->equivalent($joined));
        self::assertTrue($joined->separate('$b', ['nested', 'x'])->equivalent(NestedArrayBacking::empty()));
    }

    #[Test]
    public function backingIdentitiesNormalizePhpKeysWithoutCollisions(): void
    {
        self::assertSame(ReferenceSlot::arrayBackingName('$a', [1, -2]), ReferenceSlot::arrayBackingName('$a', ['1', '-2']));
        self::assertNotSame(ReferenceSlot::arrayBackingName('$a', [1]), ReferenceSlot::arrayBackingName('$a', ['01']));
        self::assertNotSame(ReferenceSlot::arrayBackingName('$a', ['x', 'y']), ReferenceSlot::arrayBackingName('$a', ['y', 'x']));
        self::assertNotSame(ReferenceSlot::arrayBackingName('$a', ['x']), ReferenceSlot::arrayBackingName('$b', ['x']));
        self::assertNotSame(ReferenceSlot::arrayBackingName('$a', ['x']), ReferenceSlot::arrayStorageName('$a', 'x'));
        self::assertNotSame(ReferenceSlot::arrayBackingName('$a', ['x']), ReferenceSlot::arrayPathStorageName('$a', ['x', 'y']));
        $backing = NestedArrayBacking::empty()->share('$b', '$a', ['slot' => ['1', 'x']]);
        self::assertTrue($backing->hasPendingLeaf('$a', [1, 'different']));
        self::assertFalse($backing->hasPendingLeaf('$a', ['01', 'x']));
        self::assertSame(0, $backing->separate('$b', [1, 'x'])->pairCount());
    }

    #[Test]
    public function aggregateBackingPairBudgetIsInclusiveAndAbsorbing(): void
    {
        $pairs = [];
        // Two cliques: C(45,2)=990 and C(8,2)=28, plus six disjoint edges.
        self::appendGroup($pairs, 'large', 45);
        self::appendGroup($pairs, 'small', 8);
        for ($i = 0; $i < 6; ++$i) {
            self::appendGroup($pairs, 'pair' . $i . '_', 2);
        }

        self::assertSame(1024, NestedArrayBacking::empty()->sharePairs($pairs)->pairCount());
        $state = ArrayValueState::empty()->assign('$kept', ArraySnapshot::empty());
        $bounded = $state->shareExtraction($pairs);
        self::assertFalse($bounded->isSaturated);
        self::assertNotNull($bounded->valueOf('$kept'));
        $extra = ArrayValueState::empty()->markSharedCopy('$overflowA', '$overflowB');
        $overflow = $bounded->join($extra);
        self::assertTrue($overflow->isSaturated);
        self::assertTrue($extra->join($bounded)->equivalent($overflow));
        self::assertNull($overflow->valueOf('$kept'));
        self::assertTrue($overflow->mayShareBacking('$unknownA', '$unknownB'));
        self::assertSame($overflow, $overflow->assign('$new', ArraySnapshot::empty()));
        self::assertSame($overflow, $overflow->separate('$overflowA'));
    }

    /** @param array<string, string> $pairs */
    private static function appendGroup(array &$pairs, string $prefix, int $size): void
    {
        $source = ReferenceSlot::arrayBackingName('$' . $prefix . '0', []);
        for ($i = 1; $i < $size; ++$i) {
            $pairs[ReferenceSlot::arrayBackingName('$' . $prefix . $i, [])] = $source;
        }
    }

    #[Test]
    public function ownerCapacityAndReleaseBoundary(): void
    {
        $state = ArrayValueState::empty();
        $shape = ArraySnapshot::empty();
        for ($i = 0; $i < 128; ++$i) {
            $state = $state->assign('$a' . $i, $shape);
            self::assertFalse($state->isSaturated);
        }

        self::assertSame($shape, $state->valueOf('$a127'));
        $overflow = $state->assign('$extra', $shape);
        self::assertTrue($overflow->isSaturated);
        self::assertNull($overflow->valueOf('$a0'));
        self::assertTrue($state->assign('$a0', $shape)->equivalent($state));
        $reused = $state->assign('$a0', null)->assign('$extra', $shape);
        self::assertFalse($reused->isSaturated);
        self::assertNull($reused->valueOf('$a0'));
        self::assertSame($shape, $reused->valueOf('$extra'));
    }
}
