<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ArraySnapshot through its own API: the order a write at an unknown key
 * leaves, the budget of 512 tree cells at its exact value, references that
 * a join cannot keep, the precondition of a reference slot, and equivalence
 * of shapes whose keys differ.
 */
final class MutationArraySnapshotEdgesTest extends TestCase
{
    #[Test]
    public function aWriteAtAnUnknownKeyLeavesTheOrderUnknown(): void
    {
        $forward  = self::list(0, 1)->writeUnknown(self::int(), integerOnly: true);
        $backward = self::snapshot([1 => self::int(), 0 => self::int()])->writeUnknown(self::int(), integerOnly: true);
        self::assertNotNull($forward);
        self::assertNotNull($backward);
        $joined = $forward->join($backward);
        self::assertNotNull($joined);

        // The join cannot know the order of keys written in two orders; nor can a write at an unknown key.
        self::assertTrue($forward->equivalent($joined));
    }

    #[Test]
    public function absentKeysAreDroppedAt512TreeCells(): void
    {
        // Four nested arrays under string keys and an integer tail: 4 + 507 + 1 tree cells.
        $open = self::snapshot([
            'a' => HeapCell::forArray(self::list(...\range(0, 127))),
            'b' => HeapCell::forArray(self::list(...\range(0, 127))),
            'c' => HeapCell::forArray(self::list(...\range(0, 127))),
            'd' => HeapCell::forArray(self::list(...\range(0, 122))),
        ])->writeUnknown(self::int(), integerOnly: true);
        self::assertNotNull($open);
        self::assertSame(512, $open->treeCells());
        self::assertSame(ArrayKeyPresence::Optional, $open->withoutElement(7)->presence(7));

        $smaller = self::snapshot(['a' => HeapCell::forArray(self::list(0))])->writeUnknown(self::int(), integerOnly: true);
        self::assertNotNull($smaller);
        self::assertSame(ArrayKeyPresence::Absent, $smaller->withoutElement(7)->presence(7));
    }

    #[Test]
    public function aJoinThatLosesAReferencedElementFails(): void
    {
        // Both reference [0][0]; joined, the nested arrays hold 199 keys, past the 128 of one array.
        $integers = self::snapshot(['x' => self::int()] + \array_fill(1, 99, self::int()) + [0 => self::int()]);
        $strings  = self::snapshot(\array_combine(\array_map(static fn(int $i): string => 'k' . $i, \range(1, 99)), \array_fill(0, 99, self::int())) + [0 => self::int()]);
        $left     = self::snapshot([0 => HeapCell::forArray($integers)])->withPathReference([0, 0], 'slot');
        $right    = self::snapshot([0 => HeapCell::forArray($strings)])->withPathReference([0, 0], 'slot');
        self::assertNotNull($left);
        self::assertNotNull($right);

        self::assertNull($left->join($right));
    }

    #[Test]
    public function aReferenceSlotNeedsAnElement(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Reference requires an initialized non-array element');

        ArraySnapshot::empty()->withReferenceSlot(0, 'slot');
    }

    #[Test]
    public function shapesWithAsManyDifferentKeysAreNotEquivalent(): void
    {
        $left  = self::snapshot(['a' => self::int()])->writeUnknown(self::int(), integerOnly: false);
        $right = self::snapshot(['b' => self::int()])->writeUnknown(self::int(), integerOnly: false);
        self::assertNotNull($left);
        self::assertNotNull($right);

        self::assertFalse($left->equivalent($right));
    }

    private static function int(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }

    private static function list(int ...$keys): ArraySnapshot
    {
        return self::snapshot(\array_fill_keys($keys, self::int()));
    }

    /** @param array<int|string, HeapCell> $cells */
    private static function snapshot(array $cells): ArraySnapshot
    {
        $snapshot = ArraySnapshot::empty();

        foreach ($cells as $key => $cell) {
            $snapshot = $snapshot->write($key, $cell);
            self::assertNotNull($snapshot);
        }

        return $snapshot;
    }
}
