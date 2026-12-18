<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayUnpackPlan;
use KaririCode\Parser\Core\Semantic\ExplicitReferenceLiteralEntry;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\ReferenceLiteralEntry;
use KaririCode\Parser\Core\Semantic\ReferenceLiteralPlan;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * HeapFlowState transitions no analysed source reached: a component that
 * saturates alone, an array with element references assigned by value or
 * retyped, offsets of an array without a known value or with unknown keys,
 * an array extracted from its own element, literal and copy sources that
 * do not qualify, and the backing every entry of a literal shares. The
 * full gate left these HeapFlowState.php mutants escaped
 * (docs/quality/mutation-escaped-record-wave-1.md).
 */
final class MutationHeapFlowEdgesTest extends TestCase
{
    #[Test]
    public function aHeapThatSaturatesAloneInvalidatesTheState(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'site');
        $state  = HeapFlowState::empty()->allocate('$o', AbstractType::exactObject('C'), $region);

        for ($i = 0; $i < 1024; ++$i) {
            $state = $state->writeProperty('$o', MemoryLocation::property($region, "p{$i}"), self::int(), PointsToSet::nonHeap());
        }

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->writeProperty('$o', MemoryLocation::property($region, 'p1024'), self::int(), PointsToSet::nonHeap())->isInvalidated());
    }

    #[Test]
    public function arraysThatSaturateAloneInvalidateTheState(): void
    {
        $state = HeapFlowState::empty();

        for ($i = 0; $i < 128; ++$i) {
            $state = $state->assign("\$a{$i}", self::array(), PointsToSet::unknown(), self::flat());
        }

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->assign('$a128', self::array(), PointsToSet::unknown(), self::flat())->isInvalidated());
    }

    #[Test]
    public function anArrayWithElementReferencesIsNotAssignedByValue(): void
    {
        $state = self::withArray('$a')->registerReferenceElement('$a', 0);
        $value = $state->arrays->valueOf('$a');
        self::assertNotNull($value);

        self::assertTrue($state->assign('$b', self::array(), PointsToSet::unknown(), $value)->isInvalidated());
    }

    #[Test]
    public function anArrayWithElementReferencesKeepsItsType(): void
    {
        $state = self::withArray('$a')->registerReferenceElement('$a', 0);

        self::assertTrue($state->withTypes($state->types->assign('$a', self::int()))->isInvalidated());
    }

    #[Test]
    public function anOffsetOfAnArrayWithoutAKnownValueIsNotDetached(): void
    {
        $state = HeapFlowState::empty()->assign('$a', self::array(), PointsToSet::unknown());

        self::assertTrue($state->detachArrayPath('$a', [0])->isInvalidated());
    }

    #[Test]
    public function anOffsetOfAnArrayWithUnknownKeysIsNoReferenceSlot(): void
    {
        $open = self::flat()->writeUnknown(self::intCell(), true);
        self::assertNotNull($open);

        self::assertTrue(HeapFlowState::empty()->assign('$a', self::array(), PointsToSet::unknown(), $open)->registerReferencePath('$a', [0])->isInvalidated());
    }

    #[Test]
    public function anArrayExtractedFromItsOwnElementReplacesIt(): void
    {
        $state = self::withArray('$a', self::nested())->extractReferenceSubarray('$a', '$a', [0]);

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->valueOf('$a')?->equivalent(self::inner()));
    }

    #[Test]
    public function anExplicitSourceWithoutAnEntryIsNotBound(): void
    {
        $state = self::withInt('$x')->assignUnpackedLiteral('$t', new ArrayUnpackPlan(self::flat()), ['$x']);

        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function anExplicitLiteralWithAnEntryFromANonArrayIsNotAssigned(): void
    {
        $plan = new ReferenceLiteralPlan(self::flat(), [self::entryFromNonArray()], [new ExplicitReferenceLiteralEntry([1], new VariableNode('$x', Span::zero()))]);

        self::assertTrue(self::withInt('$x')->assignExplicitReferenceLiteral('$t', $plan, ['$x'])->isInvalidated());
    }

    #[Test]
    public function aLiteralWithAnEntryFromANonArrayIsNotAssigned(): void
    {
        $plan = new ReferenceLiteralPlan(self::flat(), [self::entryFromNonArray()]);

        self::assertTrue(HeapFlowState::empty()->assignReferenceLiteral('$t', $plan)->isInvalidated());
    }

    #[Test]
    public function anAliasedArrayIsNotCopied(): void
    {
        $state = self::withArray('$b')->assign('$c', self::array(), PointsToSet::unknown(), self::flat())->bindReference('$c', '$b');

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->copyReferenceArray('$a', '$b')->isInvalidated());
    }

    #[Test]
    public function anArrayWithoutAKnownValueIsNotCopied(): void
    {
        $state = HeapFlowState::empty()->assign('$b', self::array(), PointsToSet::unknown());

        self::assertTrue($state->copyReferenceArray('$a', '$b')->isInvalidated());
    }

    #[Test]
    public function everyEntryOfALiteralSharesItsBacking(): void
    {
        $state = self::withBoundElement('$a', '$r');
        $state = self::withBoundElement('$b', '$q', $state);
        $a     = $state->arrays->valueOf('$a');
        $b     = $state->arrays->valueOf('$b');
        self::assertNotNull($a);
        self::assertNotNull($b);
        $snapshot = ArraySnapshot::empty()->write(0, HeapCell::forArray($a->withoutReferences()))?->write(1, HeapCell::forArray($b->withoutReferences()));
        self::assertNotNull($snapshot);

        $state = $state->assignReferenceLiteral('$t', new ReferenceLiteralPlan($snapshot, [
            new ReferenceLiteralEntry([0], '$a', [], $a),
            new ReferenceLiteralEntry([1], '$b', [], $b),
        ]));

        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->hasPendingBacking('$a'));
        self::assertTrue($state->arrays->hasPendingBacking('$b'));
    }

    /** $owner = [1, 1]; $local =& $owner[0]; */
    private static function withBoundElement(string $owner, string $local, ?HeapFlowState $state = null): HeapFlowState
    {
        return self::withArray($owner, null, $state)
            ->registerReferenceElement($owner, 0)
            ->assign($local, self::int(), PointsToSet::nonHeap())
            ->bindReference($local, ReferenceSlot::arrayStorageName($owner, 0));
    }

    private static function withArray(string $name, ?ArraySnapshot $value = null, ?HeapFlowState $state = null): HeapFlowState
    {
        return ($state ?? HeapFlowState::empty())->assign($name, self::array(), PointsToSet::unknown(), $value ?? self::flat());
    }

    private static function withInt(string $name): HeapFlowState
    {
        return HeapFlowState::empty()->assign($name, self::int(), PointsToSet::nonHeap());
    }

    /** An entry whose source local holds no array. */
    private static function entryFromNonArray(): ReferenceLiteralEntry
    {
        return new ReferenceLiteralEntry([0], '$s', [], self::inner());
    }

    private static function array(): AbstractType
    {
        return AbstractType::of(Kind::Array_);
    }

    private static function int(): AbstractType
    {
        return AbstractType::of(Kind::Integer);
    }

    private static function intCell(): HeapCell
    {
        return new HeapCell(self::int(), PointsToSet::nonHeap());
    }

    /** [1, 1] */
    private static function flat(): ArraySnapshot
    {
        $flat = ArraySnapshot::empty()->write(0, self::intCell())?->write(1, self::intCell());
        self::assertNotNull($flat);

        return $flat;
    }

    /** [1] */
    private static function inner(): ArraySnapshot
    {
        $inner = ArraySnapshot::empty()->write(0, self::intCell());
        self::assertNotNull($inner);

        return $inner;
    }

    /** [[1], 1] */
    private static function nested(): ArraySnapshot
    {
        $nested = ArraySnapshot::empty()->write(0, HeapCell::forArray(self::inner()))?->write(1, self::intCell());
        self::assertNotNull($nested);

        return $nested;
    }
}
