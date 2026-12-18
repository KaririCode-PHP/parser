<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayValueState;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\NestedArrayBacking;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NestedBackingContractsTest extends TestCase
{
    #[Test]
    public function transitiveSharingAndSeparationPreserveOtherOwners(): void
    {
        $a = ReferenceSlot::arrayBackingName('$a', ['outer', 1]);
        $b = ReferenceSlot::arrayBackingName('$b', ['outer', 1]);
        $c = ReferenceSlot::arrayBackingName('$c', ['outer', 1]);
        $shared = NestedArrayBacking::empty()->sharePairs([$b => $a, $c => $b]);
        self::assertSame(3, $shared->pairCount());
        self::assertTrue($shared->mayShareParents([$a], [$c]));
        self::assertTrue($shared->hasPendingLeaf('$a', ['outer', '1', 'leaf']));
        self::assertFalse($shared->hasPendingLeaf('$a', ['outer', '01', 'leaf']));
        self::assertFalse($shared->hasPendingRoot('$a'));

        $separated = $shared->separate('$b', ['outer', 1, 'leaf']);
        self::assertSame(1, $separated->pairCount());
        self::assertFalse($separated->hasPendingLeaf('$b', ['outer', 1, 'leaf']));
        self::assertTrue($separated->mayShareParents([$a], [$c]));
        self::assertFalse($separated->mayShareParents([$a], [$b]));
        self::assertTrue($shared->hasPendingLeaf('$b', ['outer', 1, 'leaf']));
        self::assertTrue($separated->join($shared)->equivalent($shared->join($separated)));
        self::assertTrue($shared->join($shared)->equivalent($shared));
    }

    #[Test]
    public function separationTouchesAncestorsButNotLeafBackingOrSibling(): void
    {
        $parents = [[], ['outer'], ['outer', 'branch'], ['outer', 'branch', 'leaf'], ['other']];
        $pairs = [];
        foreach ($parents as $parent) {
            $pairs[ReferenceSlot::arrayBackingName('$b', $parent)] = ReferenceSlot::arrayBackingName('$a', $parent);
        }
        $shared = NestedArrayBacking::empty()->sharePairs($pairs);
        self::assertSame(5, $shared->pairCount());
        $separated = $shared->separate('$b', ['outer', 'branch', 'leaf']);
        self::assertSame(2, $separated->pairCount());
        self::assertFalse($separated->hasPendingRoot('$b'));
        self::assertFalse($separated->hasPendingLeaf('$b', ['outer', 'x']));
        self::assertFalse($separated->hasPendingLeaf('$b', ['outer', 'branch', 'x']));
        self::assertTrue($separated->hasPendingLeaf('$b', ['outer', 'branch', 'leaf', 'x']));
        self::assertTrue($separated->hasPendingLeaf('$b', ['other', 'x']));
        self::assertTrue($shared->hasPendingRoot('$b'));
    }

    #[Test]
    public function rebasedExtractionPreservesLogicalAliasAndExactPhysicalPath(): void
    {
        $source = self::nestedSource();
        $copy = $source->extractReferenceSubarray('$b', '$a', ['outer', 'inner']);
        self::assertFalse($copy->isInvalidated());
        $slot = ReferenceSlot::arrayStorageName('$b', 'x');
        self::assertTrue($copy->types->aliasRelations()->mustAlias('$r', $slot));
        self::assertTrue($copy->arrays->hasPendingPath('$a', ['outer', 'inner', 'x']));
        self::assertTrue($copy->arrays->hasPendingPath('$b', ['x']));
        self::assertFalse($copy->arrays->hasPendingPath('$a', ['outer', 'x']));
        self::assertTrue($copy->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue($copy->extractReferenceSubarray('$c', '$a', ['outer', 'inner'])->isInvalidated());

        $updated = $copy->writeReferencePath('$b', ['x'], self::cell(Kind::String_));
        self::assertFalse($updated->isInvalidated());
        self::assertFalse($updated->arrays->hasPendingBacking('$a'));
        self::assertFalse($updated->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue($updated->types->aliasRelations()->mustAlias('$r', $slot));
        self::assertTrue($updated->types->typeOf('$r')->equivalent(AbstractType::of(Kind::String_)));
        self::assertPathType($updated, '$a', ['outer', 'inner', 'x'], Kind::String_);
        self::assertPathType($updated, '$b', ['x'], Kind::String_);
        self::assertPathType($source, '$a', ['outer', 'inner', 'x'], Kind::Integer);
    }

    #[Test]
    public function nestedInsertionRebasesBothSourceAndDestinationPrefixes(): void
    {
        $state = self::nestedSource()->assign('$b', AbstractType::of(Kind::Array_), PointsToSet::unknown(), self::wrap('target', ArraySnapshot::empty()));
        $inserted = $state->insertReferenceArray('$b', ['target', 'copy'], '$a', ['outer', 'inner']);
        self::assertFalse($inserted->isInvalidated());
        self::assertTrue($inserted->arrays->hasPendingPath('$a', ['outer', 'inner', 'x']));
        self::assertTrue($inserted->arrays->hasPendingPath('$b', ['target', 'copy', 'x']));
        self::assertFalse($inserted->arrays->hasPendingPath('$b', ['target', 'x']));
        self::assertTrue($inserted->types->aliasRelations()->mustAlias('$r', ReferenceSlot::arrayPathStorageName('$b', ['target', 'copy', 'x'])));
        self::assertTrue($inserted->insertReferenceArray('$c', ['x'], '$a', ['outer', 'inner'])->isInvalidated());

        $updated = $inserted->writeReferencePath('$b', ['target', 'copy', 'x'], self::cell(Kind::Float_));
        self::assertFalse($updated->isInvalidated());
        self::assertFalse($updated->arrays->hasPendingBacking('$a'));
        self::assertFalse($updated->arrays->hasPendingBacking('$b'));
        self::assertPathType($updated, '$a', ['outer', 'inner', 'x'], Kind::Float_);
        self::assertPathType($updated, '$b', ['target', 'copy', 'x'], Kind::Float_);
    }

    #[Test]
    public function backingBudgetIsInclusiveAndAggregatesAcrossJoin(): void
    {
        $left = [];
        $right = [];
        for ($i = 0; $i < 512; ++$i) {
            $left[ReferenceSlot::arrayBackingName('$left', [$i])] = ReferenceSlot::arrayBackingName('$leftSource', [$i]);
            $right[ReferenceSlot::arrayBackingName('$right', [$i])] = ReferenceSlot::arrayBackingName('$rightSource', [$i]);
        }

        $a = ArrayValueState::empty()->shareExtraction($left);
        $b = ArrayValueState::empty()->shareExtraction($right);
        self::assertFalse($a->isSaturated);
        self::assertFalse($b->isSaturated);
        $joined = $a->join($b);
        self::assertFalse($joined->isSaturated);
        self::assertTrue($joined->hasPendingPath('$left', [511, 'x']));
        self::assertTrue($joined->hasPendingPath('$right', [511, 'x']));
        $overflow = $joined->markSharedCopy('$extra', '$extraSource');
        self::assertTrue($overflow->isSaturated);
        self::assertTrue($overflow->join($a)->equivalent($overflow));
        $released = $joined->separateNestedPath('$left', [511, 'x']);
        self::assertFalse($released->hasPendingPath('$left', [511, 'x']));
        self::assertFalse($released->markSharedCopy('$extra', '$extraSource')->isSaturated);
    }

    private static function nestedSource(): HeapFlowState
    {
        $leaf = ArraySnapshot::empty()->write('x', self::cell(Kind::Integer));
        self::assertNotNull($leaf);
        $shape = self::wrap('outer', self::wrap('inner', $leaf));
        $state = HeapFlowState::empty()
            ->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape)
            ->registerReferencePath('$a', ['outer', 'inner', 'x'])
            ->bindReference('$r', ReferenceSlot::arrayPathStorageName('$a', ['outer', 'inner', 'x']));
        self::assertFalse($state->isInvalidated());

        return $state;
    }

    private static function wrap(string $key, ArraySnapshot $child): ArraySnapshot
    {
        $result = ArraySnapshot::empty()->write($key, HeapCell::forArray($child));
        self::assertNotNull($result);

        return $result;
    }

    /** @param non-empty-list<int|string> $path */
    private static function assertPathType(HeapFlowState $state, string $owner, array $path, Kind $kind): void
    {
        $cell = $state->arrays->valueOf($owner)?->readPath($path);
        self::assertNotNull($cell);
        self::assertTrue($cell->type->equivalent(AbstractType::of($kind)));
        self::assertTrue($cell->points->equivalent(PointsToSet::nonHeap()));
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
