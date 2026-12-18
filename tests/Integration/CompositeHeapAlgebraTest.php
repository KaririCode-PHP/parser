<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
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

final class CompositeHeapAlgebraTest extends TestCase
{
    #[Test]
    public function independentScalarAndOpenArrayStatesJoinInAnyOrder(): void
    {
        $empty = HeapFlowState::empty();
        $integer = ArraySnapshot::empty()->writeUnknown(self::cell(Kind::Integer), true);
        $mixed = ArraySnapshot::empty()->writeUnknown(self::cell(Kind::String_), false);
        $explicit = ArraySnapshot::empty()->write('x', self::cell(Kind::Float_));
        self::assertNotNull($integer);
        self::assertNotNull($mixed);
        self::assertNotNull($explicit);
        $array = AbstractType::of(Kind::Array_);
        $a = $empty->assign(name: '$a', type: $array, value: PointsToSet::unknown(), array: $integer);
        $b = $empty->assign(name: '$a', type: $array, value: PointsToSet::unknown(), array: $mixed);
        $c = $empty->assign(name: '$a', type: $array, value: PointsToSet::unknown(), array: $explicit);
        $values = [$empty, $a, $b, $c, $a->join($b), $empty->invalidate()];
        foreach ($values as $x) {
            self::assertTrue($x->join($x)->equivalent($x));
            foreach ($values as $y) {
                $joined = $x->join($y);
                self::assertTrue($joined->equivalent($y->join($x)));
                foreach ($values as $z) {
                    self::assertTrue($joined->join($z)->equivalent($x->join($y->join($z))));
                }
            }
        }

        $joined = $a->join($b)->join($c);
        self::assertFalse($joined->isInvalidated());
        $shape = $joined->arrays->valueOf('$a');
        self::assertNotNull($shape);
        self::assertNotNull($cell = $shape->readIfPresent('x'));
        self::assertTrue($cell->type->equivalent(AbstractType::of(Kind::String_, Kind::Float_)));
    }

    #[Test]
    public function propertyReferenceJoinsSynchronizeAllRepresentations(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'owner');
        $location = MemoryLocation::property($region, 'value');
        $base = HeapFlowState::empty()
            ->allocate(name: '$owner', type: AbstractType::exactObject('Owner'), region: $region)
            ->writeProperty(receiver: '$owner', location: $location, type: AbstractType::of(Kind::Integer), value: PointsToSet::nonHeap());
        $registered = $base->registerReferenceProperty($location);
        self::assertFalse($registered->isInvalidated());
        $states = [];
        foreach ([Kind::Integer, Kind::String_, Kind::Float_] as $kind) {
            $states[] = $registered->writeProperty(receiver: '$owner', location: $location, type: AbstractType::of($kind), value: PointsToSet::nonHeap());
        }

        [$a, $b, $c] = $states;
        $left = $a->join($b)->join($c);
        $right = $a->join($b->join($c));
        self::assertFalse($left->isInvalidated());
        self::assertTrue($left->equivalent($right));
        self::assertTrue($a->join($b)->equivalent($b->join($a)));
        self::assertTrue($a->join($a)->equivalent($a));
        self::assertTrue($left->heap->read($location)->equivalent(AbstractType::of(Kind::Integer, Kind::String_, Kind::Float_)));
        self::assertTrue($left->heap->readPoints($location)->equivalent(PointsToSet::nonHeap()));
        self::assertTrue($registered->join($base)->isInvalidated());
        self::assertTrue($base->join($registered)->isInvalidated());
        self::assertTrue($registered->expose(PointsToSet::region($region))->isInvalidated());
    }

    #[Test]
    public function referenceArrayJoinAndLayoutMismatchFailClosed(): void
    {
        $shape = ArraySnapshot::empty()->write('x', self::cell(Kind::Integer));
        self::assertNotNull($shape);
        $base = HeapFlowState::empty()->assign(name: '$a', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $shape);
        $ref = $base->registerReferenceElement('$a', 'x');
        self::assertFalse($ref->isInvalidated());
        $a = $ref->writeArrayElement(name: '$a', key: 'x', cell: self::cell(Kind::Integer));
        $b = $ref->writeArrayElement(name: '$a', key: 'x', cell: self::cell(Kind::String_));
        $c = $ref->writeArrayElement(name: '$a', key: 'x', cell: self::cell(Kind::Float_));
        $left = $a->join($b)->join($c);
        self::assertFalse($left->isInvalidated());
        self::assertTrue($left->equivalent($a->join($b->join($c))));
        self::assertTrue($a->join($b)->equivalent($b->join($a)));
        self::assertTrue($a->join($a)->equivalent($a));
        $snapshot = $left->arrays->valueOf('$a');
        self::assertNotNull($snapshot);
        self::assertNotNull($cell = $snapshot->read('x'));
        self::assertTrue($cell->type->equivalent(AbstractType::of(Kind::Integer, Kind::String_, Kind::Float_)));
        self::assertTrue($ref->join($base)->isInvalidated());
        self::assertTrue($base->join($ref)->isInvalidated());
    }

    #[Test]
    public function scalarAssignmentTransferIsMonotoneOnIndependentStates(): void
    {
        $span = Span::zero();
        $node = new AssignNode(
            operator: TokenKind::Assign,
            target: new VariableNode('$x', $span),
            value: new LiteralNode(literalKind: TokenKind::LiteralInteger, value: '1', nodeSpan: $span),
            nodeSpan: $span,
        );
        $domain = new PhpHeapTransfer('algebra');
        $empty = HeapFlowState::empty();
        $a = $empty->assign('$y', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $b = $empty->assign('$y', AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        $upper = $a->join($b);
        $output = $domain->transfer($node, $a, FlowEdgeKind::Next);
        $upperOutput = $domain->transfer($node, $upper, FlowEdgeKind::Next);
        self::assertNotNull($output);
        self::assertNotNull($upperOutput);
        self::assertFalse($upperOutput->isInvalidated());
        self::assertTrue($output->join($upperOutput)->equivalent($upperOutput));
        self::assertTrue($upperOutput->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($upperOutput->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer, Kind::String_)));
    }

    #[Test]
    public function unknownReferenceLayoutsAndAliasedOwnersAreRejected(): void
    {
        $shape = ArraySnapshot::empty()->write('x', self::cell(Kind::Integer));
        self::assertNotNull($shape);
        $base = HeapFlowState::empty()->assign(name: '$a', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $shape);
        $aliased = $base->bindReference('$b', '$a');
        self::assertFalse($aliased->isInvalidated());
        self::assertTrue($aliased->registerReferenceElement('$a', 'x')->isInvalidated());
        self::assertTrue($base->writeReferencePath(name: '$a', path: ['x'], cell: self::cell(Kind::String_))->isInvalidated());

        $unknown = ArraySnapshot::empty()->write('x', new HeapCell(AbstractType::of(Kind::Integer), PointsToSet::unknown()));
        self::assertNotNull($unknown);
        $state = HeapFlowState::empty()->assign(name: '$a', type: AbstractType::of(Kind::Array_), value: PointsToSet::unknown(), array: $unknown);
        self::assertTrue($state->registerReferenceElement('$a', 'x')->isInvalidated());
        self::assertTrue($base->join($base->invalidate())->isInvalidated());
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
