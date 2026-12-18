<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompositeLocalReferenceTransferTest extends TestCase
{
    #[Test]
    public function strongAssignmentUpdatesTypesAndPointsTo(): void
    {
        $state = self::analyse('$a = 1; $b =& $a; $c =& $b; $b = new A();');
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        self::assertSame(AllocationMultiplicity::AtMostOne, $state->points->multiplicity($region));

        foreach (['$a', '$b', '$c'] as $name) {
            self::assertSame('a', $state->types->typeOf($name)->exactClass());
            self::assertTrue($state->points->pointsTo($name)->equivalent($state->points->pointsTo('$a')));
        }
    }

    #[Test]
    public function possibleAliasReceivesWeakTypeAndPointsToUpdate(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); if ($flag) { $b =& $a; } $b = false;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::exactObject('A')->join(AbstractType::of(Kind::False_))));
        self::assertTrue($state->points->pointsTo('$a')->mayBeNonHeap);
        self::assertCount(1, $state->points->pointsTo('$a')->regions());
        self::assertNull($state->points->uniqueObjectRegion('$a'));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function arrayReferenceAndIndependentCopyAreDistinct(): void
    {
        $state = self::analyse('$a = [1]; $copy = $a; $b =& $a; $b[0] = false; $x = $a[0]; $y = $copy[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        $a = $state->arrays->valueOf('$a');
        $b = $state->arrays->valueOf('$b');
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertTrue($a->equivalent($b));
    }

    #[Test]
    public function possibleArrayAliasJoinsCompatibleSnapshots(): void
    {
        $state = self::analyse('$a = [1]; $b = ["x"]; if ($flag) { $b =& $a; } $b[0] = false; $x = $a[0]; $y = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function possibleArrayAliasWithDifferentShapesRetainsOptionalKey(): void
    {
        $state = self::analyse('$a = [1]; $b = [1]; if ($flag) { $b =& $a; } $b[1] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        $shape = $state->arrays->valueOf('$a');
        self::assertNotNull($shape);
        self::assertNull($shape->read(1));
        self::assertNotNull($shape->readIfPresent(1));
        self::assertNotNull($state->arrays->valueOf('$b')?->read(1));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function rebindingDoesNotWriteFormerAliases(): void
    {
        $state = self::analyse('$a = [1]; $b =& $a; $c = ["x"]; $b =& $c; $b[0] = false; $x = $a[0]; $y = $c[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function unsetDetachesOnlyNamedLocal(): void
    {
        $state = self::analyse('$a = [1]; $b =& $a; unset($b); $b = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::False_)));
        self::assertNull($state->arrays->valueOf('$b'));
    }

    #[Test]
    public function scalarWriteClearsAliasedArraySnapshots(): void
    {
        $state = self::analyse('$a = [1]; $b =& $a; $b = false;');
        self::assertFalse($state->isInvalidated());
        self::assertNull($state->arrays->valueOf('$a'));
        self::assertNull($state->arrays->valueOf('$b'));
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function loopConvergesWithPossibleAliases(): void
    {
        $state = self::analyse('$a = 1; $b = "x"; while ($flag) { $b =& $a; } $b = false;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function defaultModeAndUnsupportedReferenceTargetsRemainConservative(): void
    {
        self::assertTrue(self::analyse('$a = 1; $b =& $a;', false)->isInvalidated());

        foreach (['$b =& $a[$index];', '$a[9] =& $b;', '$b =& $o->x;', '$o->x =& $b;', 'mutate($b);', 'unset($a[$index]);', '$c =& $a; unset($a[0]);'] as $effect) {
            $state = self::analyse('$a = [1]; $b = 1; $o = new A(); ' . $effect);
            self::assertTrue($state->isInvalidated(), $effect);
        }
    }

    private static function analyse(string $source, bool $trackReferences = true): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $policy = new HeapTransferPolicy(
            allocationProof: static function (NewNode $node): ?string {
                $class = $node->class_();

                return $class instanceof NameNode && $node->arguments() === [] ? $class->name() : null;
            },
        );
        $domain = new PhpHeapTransfer(scopeId: 'reference-fixture', policy: $policy, trackLocalReferences: $trackReferences);
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
