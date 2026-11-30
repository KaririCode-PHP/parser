<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\NewNode;
use KaririCode\Parser\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity as Multiplicity;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AbstractType;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\DataFlowSolver;
use KaririCode\Parser\Semantic\HeapFlowState;
use KaririCode\Parser\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Semantic\MemoryLocation;
use KaririCode\Parser\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\TestCase;

final class PhpHeapTransferTest extends TestCase
{
    public function testLocalCopyPreservesObjectIdentityAndStrongPropertyUpdate(): void
    {
        $state = self::analyse('$a = new A(); $b = $a; $a->x = 1; $b->x = false;');
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        self::assertNotNull($state->points->uniqueObjectRegion('$b'));
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertSame('a', $state->types->typeOf('$b')->exactClass());
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->equivalent(AbstractType::of(Kind::False_)));
    }

    public function testBranchJoinCombinesFieldTypes(): void
    {
        $state = self::analyse('$a = new A(); if ($flag) { $a->x = 1; } else { $a->x = "x"; }');
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->equivalent(AbstractType::of(Kind::Integer, Kind::String_)));
    }

    public function testRepeatedAllocationLosesSingletonAndFieldPrecision(): void
    {
        $state = self::analyse('do { $a = new A(); $a->x = 1; } while ($flag);');
        $region = $state->points->pointsTo('$a')->singletonRegion();
        self::assertNotNull($region);
        self::assertSame(Multiplicity::Many, $state->points->multiplicity($region));
        self::assertNull($state->points->uniqueObjectRegion('$a'));
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->isUnknown());
    }

    public function testReturnExposesContainedObjectsButPreservesUnrelatedCells(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $c = new C(); $b->x = 1; $c->x = 2; $a->child = $b; return $a;');
        $a = $state->points->uniqueObjectRegion('$a');
        $b = $state->points->uniqueObjectRegion('$b');
        $c = $state->points->uniqueObjectRegion('$c');
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNotNull($c);
        self::assertTrue($state->escapes->mayEscape($a));
        self::assertTrue($state->escapes->mayEscape($b));
        self::assertFalse($state->escapes->mayEscape($c));
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $b, name: 'x', declaringClass: 'b'))->isUnknown());
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $c, name: 'x', declaringClass: 'c'))->equivalent(AbstractType::of(Kind::Integer)));
    }

    public function testUncertifiedAllocationAndPropertyWriteAreRejected(): void
    {
        $state = self::analyse('$a = new A();', new HeapTransferPolicy());
        self::assertTrue($state->isInvalidated());

        $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...));
        $state = self::analyse('$a = new A(); $a->x = 1;', $policy);
        self::assertTrue($state->isInvalidated());
    }

    public function testUnsupportedOperationsInvalidateEveryComponent(): void
    {
        foreach (['mutate($a);', '$a->$field = 1;', '$b =& $a;', '$a->x = new B();', '$b = $a->x;', '$a[0] = 1;'] as $effect) {
            $state = self::analyse('$a = new A(); ' . $effect);
            self::assertTrue($state->isInvalidated(), $effect);
            self::assertTrue($state->types->hasUnknownAliases, $effect);
            self::assertTrue($state->points->isSaturated, $effect);
            self::assertTrue($state->heap->isSaturated, $effect);
            self::assertTrue($state->escapes->isSaturated, $effect);
        }
    }

    public function testScalarAssignmentAndReturnDoNotInventHeapRegions(): void
    {
        $state = self::analyse('$x = 1; $y = $x; return $y;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->points->pointsTo('$y')->mayBeNonHeap);
        self::assertSame([], $state->escapes->escapedRegions());
    }

    public function testUnknownReturnSaturatesAllComponents(): void
    {
        $state = self::analyse('$a = new A(); return $unknown;');
        self::assertTrue($state->isInvalidated());
        self::assertTrue($state->escapes->isSaturated);
        self::assertTrue($state->heap->isSaturated);
    }

    public function testProductJoinAndInvalidationAreStable(): void
    {
        $state = HeapFlowState::empty();
        $other = self::analyse('$x = 1;');
        self::assertTrue($other->join($other)->equivalent($other));
        self::assertTrue($state->join($other)->equivalent($other->join($state)));
        self::assertTrue($state->join($other->invalidate())->equivalent($other->invalidate()));
    }

    private static function allocationProof(NewNode $node): ?string
    {
        $class = $node->class_();

        return $class instanceof NameNode && $node->arguments() === [] ? $class->name() : null;
    }

    private static function propertyProof(PropertyAccessNode $node, AbstractType $receiver, AbstractType $value): ?string
    {
        // Test fixture contract: all named properties are ordinary, accessible
        // untyped slots, and constructors do not perform ambient effects.
        return $receiver->exactClass();
    }

    private static function analyse(string $source, ?HeapTransferPolicy $policy = null): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $policy ??= new HeapTransferPolicy(self::allocationProof(...), self::propertyProof(...));
        $domain = new PhpHeapTransfer('fixture', $policy);
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
