<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ArrayShapeCertificationTest extends TestCase
{
    #[Test]
    public function refinementPreservesNestedArrayFacts(): void
    {
        $inner = self::snapshot('x');
        $outer = ArraySnapshot::empty()->write('nested', HeapCell::forArray($inner));
        self::assertNotNull($outer);
        $refined = $outer->refinePath(['nested'], AbstractType::of(Kind::Array_), false);
        self::assertNotNull($refined);
        $nested = $refined->read('nested')?->array;
        self::assertNotNull($nested);
        self::assertTrue($inner->equivalent($nested));
        self::assertNull($outer->refinePath(['missing', 'x'], AbstractType::of(Kind::Integer), false));
        self::assertNull($inner->refinePath(['x', 'missing'], AbstractType::of(Kind::Integer), false));
    }

    #[Test]
    public function projectionAndRebindingRetainOnlyIntendedReferenceSlots(): void
    {
        $inner = self::snapshot('x');
        $outer = ArraySnapshot::empty()->write('nested', HeapCell::forArray($inner));
        self::assertNotNull($outer);
        $outer = $outer->write('other', self::cell());
        self::assertNotNull($outer);
        $outer = $outer->withReferenceSlot('other', '$a');
        $outer = $outer->withPathReference(['nested', 'x'], '$z');
        self::assertNotNull($outer);
        $projected = $outer->projectSubarray(['nested']);
        self::assertNotNull($projected);
        self::assertSame(['$z' => ['x']], $projected->referencePaths());
        $rebound = $outer->withPathReference(['nested', 'x'], '$replacement');
        self::assertNotNull($rebound);
        self::assertSame(['$a' => ['other'], '$replacement' => ['nested', 'x']], $rebound->referencePaths());
        self::assertSame(['$replacement' => ['nested', 'x']], $rebound->withoutElement('other')->referencePaths());
    }

    #[Test]
    public function flatReferencesHaveCanonicalOrderAndCompleteMembership(): void
    {
        $snapshot = self::snapshot('z')->write('a', self::cell());
        self::assertNotNull($snapshot);
        $snapshot = $snapshot->withReferenceSlot('z', '$first')->withReferenceSlot('a', '$second');
        self::assertSame(['a' => '$second', 'z' => '$first'], $snapshot->referenceSlots());
        $removed = $snapshot->withoutElement('z');
        self::assertSame(['a' => '$second'], $removed->referenceSlots());
        self::assertSame(['a' => '$second', 'z' => '$first'], $snapshot->referenceSlots());
    }

    #[Test]
    public function missingAndScalarParentsAreNotTraversable(): void
    {
        $snapshot = self::snapshot('scalar');
        self::assertNull($snapshot->readPath(['missing', 'x']));
        self::assertNull($snapshot->readPath(['scalar', 'x']));
        self::assertNull($snapshot->withoutPath(['missing', 'x']));
        self::assertNull($snapshot->withoutPath(['scalar', 'x']));
    }

    private static function snapshot(string $key): ArraySnapshot
    {
        $snapshot = ArraySnapshot::empty()->write($key, self::cell());
        self::assertNotNull($snapshot);

        return $snapshot;
    }

    private static function cell(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }
}
