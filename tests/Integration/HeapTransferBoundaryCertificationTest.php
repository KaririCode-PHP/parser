<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HeapTransferBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function allocationIdentityIncludesScopeAndOffset(): void
    {
        $policy = new HeapTransferPolicy(allocationProof: static fn(Expr\NewNode $node): string => 'C');
        foreach ([['scope', 12], ['scope', 13], ['other', 12]] as [$scope, $offset]) {
            $span = new Span(new Position(1, $offset, $offset), new Position(1, $offset + 1, $offset + 1));
            $assignment = new Expr\AssignNode(TokenKind::Assign, new Expr\VariableNode('$a', $span), new Expr\NewNode(new Expr\NameNode('C', $span), [], $span), $span);
            $state = (new PhpHeapTransfer($scope, $policy))->transfer($assignment, HeapFlowState::empty(), FlowEdgeKind::Next);
            self::assertNotNull($state);
            self::assertFalse($state->isInvalidated());
            $region = $state->points->pointsTo('$a')->singletonRegion();
            self::assertNotNull($region);
            self::assertSame($scope . ':' . $offset, $region->site);
            self::assertSame(HeapRegionKind::Object_, $region->kind);
        }
    }

    #[Test]
    public function missingArraySnapshotCannotBeWrittenThroughUnknownKey(): void
    {
        $span = Span::zero();
        $target = new Expr\ArrayAccessNode(new Expr\VariableNode('$a', $span), new Expr\VariableNode('$key', $span), $span);
        $assignment = new Expr\AssignNode(TokenKind::Assign, $target, new Expr\LiteralNode(TokenKind::LiteralInteger, '1', $span), $span);
        $input = HeapFlowState::empty()->assign('$a', AbstractType::of(Kind::Array_), PointsToSet::unknown())->assign('$key', AbstractType::of(Kind::Integer), PointsToSet::nonHeap());
        $state = (new PhpHeapTransfer('scope'))->transfer($assignment, $input, FlowEdgeKind::Next);
        self::assertNotNull($state);
        self::assertTrue($state->isInvalidated());
        self::assertFalse($input->isInvalidated());
    }

    #[Test]
    public function propertyReferenceRejectsNullsafeOrDynamicNameIndependently(): void
    {
        $span = Span::zero();
        $object = new Expr\VariableNode('$obj', $span);
        $policy = new HeapTransferPolicy(referenceProof: static fn(Expr\PropertyAccessNode $node, AbstractType $type): string => 'C');
        $region = new HeapRegion(HeapRegionKind::Object_, 'scope:1');
        $input = HeapFlowState::empty()->allocate('$obj', AbstractType::exactObject('C'), $region);
        foreach ([new Expr\PropertyAccessNode($object, 'value', true, $span), new Expr\PropertyAccessNode($object, 'value', false, $span, new Expr\VariableNode('$name', $span))] as $property) {
            $reference = new Expr\UnaryNode(TokenKind::Ampersand, $property, true, $span);
            $assignment = new Expr\AssignNode(TokenKind::Assign, new Expr\VariableNode('$r', $span), $reference, $span);
            $state = (new PhpHeapTransfer('scope', $policy, trackLocalReferences: true))->transfer($assignment, $input, FlowEdgeKind::Next);
            self::assertNotNull($state);
            self::assertTrue($state->isInvalidated());
        }
    }
}
