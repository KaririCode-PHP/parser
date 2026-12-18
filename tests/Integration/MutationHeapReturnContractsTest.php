<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationHeapReturnContractsTest extends TestCase
{
    #[Test]
    public function returningObjectExposesOnlyReachableHeapFacts(): void
    {
        $a = new HeapRegion(HeapRegionKind::Object_, 'a');
        $b = new HeapRegion(HeapRegionKind::Object_, 'b');
        $fieldA = MemoryLocation::property(region: $a, name: 'value', declaringClass: 'A');
        $fieldB = MemoryLocation::property(region: $b, name: 'value', declaringClass: 'B');
        $int = AbstractType::of(Kind::Integer);
        $state = HeapFlowState::empty()
            ->allocate('$a', AbstractType::exactObject('A'), $a)
            ->allocate('$b', AbstractType::exactObject('B'), $b)
            ->writeProperty('$a', $fieldA, $int, PointsToSet::nonHeap())
            ->writeProperty('$b', $fieldB, $int, PointsToSet::nonHeap());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->heap->read($fieldA)->equivalent($int));
        self::assertTrue($state->heap->read($fieldB)->equivalent($int));

        $span = Span::zero();
        $transfer = new PhpHeapTransfer('test');
        $returned = $transfer->transfer(new ReturnNode(new VariableNode('$a', $span), $span), $state, FlowEdgeKind::Return_);
        self::assertNotNull($returned);
        self::assertFalse($returned->isInvalidated());
        self::assertTrue($returned->escapes->mayEscape($a));
        self::assertFalse($returned->escapes->mayEscape($b));
        self::assertTrue($returned->heap->read($fieldA)->isUnknown());
        self::assertTrue($returned->heap->read($fieldB)->equivalent($int));
        self::assertTrue($state->heap->read($fieldA)->equivalent($int));
    }

    #[Test]
    public function bareReturnPreservesStateAndFloatReturnDoesNotInvalidate(): void
    {
        $span = Span::zero();
        $state = HeapFlowState::empty()->assign('$x', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $transfer = new PhpHeapTransfer('test');
        self::assertSame($state, $transfer->transfer(new ReturnNode(null, $span), $state, FlowEdgeKind::Return_));
        $node = new ReturnNode(new LiteralNode(literalKind: TokenKind::LiteralFloat, value: '1.25', nodeSpan: $span), $span);
        $result = $transfer->transfer($node, $state, FlowEdgeKind::Return_);
        self::assertNotNull($result);
        self::assertFalse($result->isInvalidated());
        self::assertTrue($state->equivalent($result));
    }

    #[Test]
    public function referencedSnapshotsCannotBeImportedByOrdinaryAssignment(): void
    {
        $shape = ArraySnapshot::empty()->write('x', self::scalar());
        self::assertNotNull($shape);
        $referenced = $shape->withReferenceSlot('x', '$slot');
        $state = HeapFlowState::empty();
        $array = AbstractType::of(Kind::Array_);
        self::assertFalse($state->assign('$a', $array, PointsToSet::unknown(), $shape)->isInvalidated());
        self::assertTrue($state->assign('$a', $array, PointsToSet::unknown(), $referenced)->isInvalidated());
        self::assertTrue($state->invalidate()->assign('$a', $array, PointsToSet::unknown(), $shape)->isInvalidated());
    }

    #[Test]
    public function missingReferenceRegistrationAndWritesInvalidateConservatively(): void
    {
        $empty = HeapFlowState::empty();
        self::assertTrue($empty->registerReferencePath('$missing', ['x'])->isInvalidated());
        self::assertTrue($empty->writeArrayElement('$missing', 'x', self::scalar())->isInvalidated());
        self::assertTrue($empty->detachArrayPath('$missing', ['x'])->isInvalidated());
        self::assertTrue($empty->extractReferenceSubarray('$out', '$missing', ['x'])->isInvalidated());
        $shape = ArraySnapshot::empty()->write('x', self::scalar());
        self::assertNotNull($shape);
        $state = $empty->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $shape);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->registerReferencePath('$a', ['missing'])->isInvalidated());
        $registered = $state->registerReferencePath('$a', ['x']);
        self::assertFalse($registered->isInvalidated());
        self::assertSame($registered, $registered->registerReferencePath('$a', ['x']));
    }

    #[Test]
    public function extractingPlainSubarrayPreservesItsValuesAndParent(): void
    {
        $child = ArraySnapshot::empty()->write('x', self::scalar());
        self::assertNotNull($child);
        $parent = ArraySnapshot::empty()->write('nested', HeapCell::forArray($child));
        self::assertNotNull($parent);
        $state = HeapFlowState::empty()->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown(), $parent);
        $extracted = $state->extractReferenceSubarray('$b', '$a', ['nested']);
        self::assertFalse($extracted->isInvalidated());
        $actual = $extracted->arrays->valueOf('$b');
        self::assertNotNull($actual);
        self::assertTrue($actual->equivalent($child));
        $original = $extracted->arrays->valueOf('$a');
        self::assertNotNull($original);
        self::assertTrue($original->equivalent($parent));
    }

    #[Test]
    public function scalarAssignmentWithoutKeyCandidatesClearsOldFacts(): void
    {
        $state = HeapFlowState::empty()->assignCell('$x', self::scalar(), [1]);
        self::assertSame([1], $state->types->keyCandidates('$x'));
        $updated = $state->assignCell('$x', self::scalar(), null);
        self::assertFalse($updated->isInvalidated());
        self::assertNull($updated->types->keyCandidates('$x'));
        self::assertTrue($updated->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    private static function scalar(): HeapCell
    {
        return new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
    }
}
