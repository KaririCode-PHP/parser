<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeapFlowBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function assignmentRejectsUnregisteredReferenceSnapshots(): void
    {
        $cell = self::integerCell();
        $snapshot = ArraySnapshot::empty()->write('x', $cell);
        self::assertNotNull($snapshot);
        $referenced = $snapshot->withPathReference(['x'], '$external');
        self::assertNotNull($referenced);
        $state = HeapFlowState::empty();
        self::assertTrue($state->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $referenced)->isInvalidated());
        self::assertFalse($state->isInvalidated());
    }

    #[Test]
    public function unknownArrayAndScalarReferenceOperationsFailClosed(): void
    {
        $state = HeapFlowState::empty();
        self::assertTrue($state->copyReferenceArray('$b', '$a')->isInvalidated());
        self::assertTrue($state->registerReferenceElement('$a', 'x')->isInvalidated());
        self::assertTrue($state->detachArrayPath('$a', ['x'])->isInvalidated());
        self::assertTrue($state->writeReferencePath('$a', ['x'], self::integerCell())->isInvalidated());
    }

    #[Test]
    public function copyingPlainNestedArrayRetainsValueWithoutReferences(): void
    {
        $inner = ArraySnapshot::empty()->write('x', self::integerCell());
        self::assertNotNull($inner);
        $outer = ArraySnapshot::empty()->write('nested', HeapCell::forArray($inner));
        self::assertNotNull($outer);
        $state = HeapFlowState::empty()->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $outer);
        $copy = $state->extractReferenceSubarray('$b', '$a', ['nested']);
        self::assertFalse($copy->isInvalidated());
        $actual = $copy->arrays->valueOf('$b');
        self::assertNotNull($actual);
        self::assertTrue($inner->equivalent($actual));
    }

    #[Test]
    public function propertyReferenceRequiresSingletonObjectAllocation(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'site');
        $location = MemoryLocation::property($region, 'value');
        $type = AbstractType::exactObject('C');
        $integer = AbstractType::of(Kind::Integer);
        $state = HeapFlowState::empty()->allocate('$a', $type, $region);
        $state = $state->writeProperty('$a', $location, $integer, PointsToSet::nonHeap());
        self::assertFalse($state->registerReferenceProperty($location)->isInvalidated());
        $repeated = $state->allocate('$b', $type, $region);
        self::assertTrue($repeated->registerReferenceProperty($location)->isInvalidated());
        $array = new HeapRegion(HeapRegionKind::Array_, 'array-site');
        $arrayState = HeapFlowState::empty()->allocate('$a', AbstractType::of(Kind::Array_), $array);
        self::assertTrue($arrayState->registerReferenceProperty(MemoryLocation::element($array, 'x'))->isInvalidated());
    }

    private static function integerCell(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }
}
