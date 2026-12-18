<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PropertyReferenceTransferTest extends TestCase
{
    #[Test]
    public function localReferenceWritesThroughToProperty(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $r =& $o->x; $r = false; $y = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->heap->read(self::field($state))->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function propertyReferenceWritesThroughToLocalAliases(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $r = 2; $s =& $r; $o->x =& $r; $o->x = false;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$r')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$s')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->heap->read(self::field($state))->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function propertyToPropertyReferenceSharesObjectIdentity(): void
    {
        $state = self::analyse('$o = new A(); $p = new A(); $v = new B(); $o->x = 1; $p->x = 2; $p->x =& $o->x; $p->x = $v; $r = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertSame('b', $state->types->typeOf('$r')->exactClass());
        self::assertTrue($state->points->pointsTo('$r')->equivalent($state->points->pointsTo('$v')));
        self::assertTrue($state->heap->readPoints(self::field($state))->equivalent($state->points->pointsTo('$v')));
    }

    #[Test]
    public function rebindingDoesNotWriteFormerLocalReferenceGroup(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $r =& $o->x; $s = "x"; $r =& $s; $r = false; $y = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$s')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function unsetLocalDoesNotUnsetProperty(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $r =& $o->x; unset($r); $r = false; $y = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function possibleAliasUpdatesPropertyWeaklyWhenSlotSetsMatch(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $r =& $o->x; $s = 2; if ($flag) { $r =& $s; } $r = false; $y = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function differentRegisteredSlotSetsInvalidateAtJoin(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; if ($flag) { $r =& $o->x; } $r = false;');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function escapedOwnerAndArrayValueInvalidateReferenceFacts(): void
    {
        foreach (['return $o;', '$r = [1];', 'mutate($r);'] as $effect) {
            $state = self::analyse('$o = new A(); $o->x = 1; $r =& $o->x; ' . $effect);
            self::assertTrue($state->isInvalidated(), $effect);
        }
    }

    #[Test]
    public function missingProofAndUnknownPropertyValueAreRejected(): void
    {
        self::assertTrue(self::analyse('$o = new A(); $o->x = 1; $r =& $o->x;', false)->isInvalidated());
        self::assertTrue(self::analyse('$o = new A(); $r =& $o->x;')->isInvalidated());
        self::assertTrue(self::analyse('$o = new A(); $o->x = 1; $r =& $o->$name;')->isInvalidated());
    }

    #[Test]
    public function repeatedAllocationCannotReuseReferenceStorage(): void
    {
        $state = self::analyse('do { $o = new A(); $o->x = 1; $r =& $o->x; } while ($flag);');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function explicitLiteralCertifiedPropertyReference(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $a = [&$o->x]; $a[0] = false; $y = $o->x; $o->x = true; $z = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$z')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function explicitLiteralRejectsUncertifiedProperty(): void
    {
        self::assertTrue(self::analyse('$o = new A(); $o->x = 1; $a = [&$o->x];', false)->isInvalidated());
        self::assertTrue(self::analyse('$o = new A(); $a = [&$o->x];')->isInvalidated());
    }

    #[Test]
    public function mixedLiteralWithCertifiedPropertyAndSpread(): void
    {
        $state = self::analyse('$o = new A(); $o->x = 1; $a = [2]; $b = [...$a, &$o->x]; $b[1] = false; $y = $o->x;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue(self::analyse('$o = new A(); $o->x = 1; $a = [2]; $b = [...$a, &$o->x];', false)->isInvalidated());
    }

    private static function field(HeapFlowState $state): MemoryLocation
    {
        $region = $state->points->uniqueObjectRegion('$o');
        self::assertNotNull($region);

        return MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
    }

    private static function analyse(string $source, bool $allowReference = true): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $owner = static fn(PropertyAccessNode $node, AbstractType $receiver): ?string => $receiver->exactClass();
        $policy = new HeapTransferPolicy(
            allocationProof: static function (NewNode $node): ?string {
                $class = $node->class_();

                return $class instanceof NameNode && $node->arguments() === [] ? $class->name() : null;
            },
            propertyProof: static fn(PropertyAccessNode $node, AbstractType $receiver, AbstractType $value): ?string => $receiver->exactClass(),
            readProof: $owner,
            referenceProof: $allowReference ? $owner : null,
        );
        $domain = new PhpHeapTransfer(scopeId: 'property-reference-fixture', policy: $policy, trackLocalReferences: true);
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
