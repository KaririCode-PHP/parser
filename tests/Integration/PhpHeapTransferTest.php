<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity as Multiplicity;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Core\Semantic\FunctionEffectSummary;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpHeapTransferTest extends TestCase
{
    #[Test]
    public function localCopyPreservesObjectIdentityAndStrongPropertyUpdate(): void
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

    #[Test]
    public function branchJoinCombinesFieldTypes(): void
    {
        $state = self::analyse('$a = new A(); if ($flag) { $a->x = 1; } else { $a->x = "x"; }');
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->equivalent(AbstractType::of(Kind::Integer, Kind::String_)));
    }

    #[Test]
    public function repeatedAllocationLosesSingletonAndFieldPrecision(): void
    {
        $state = self::analyse('do { $a = new A(); $a->x = 1; } while ($flag);');
        $region = $state->points->pointsTo('$a')->singletonRegion();
        self::assertNotNull($region);
        self::assertSame(Multiplicity::Many, $state->points->multiplicity($region));
        self::assertNull($state->points->uniqueObjectRegion('$a'));
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->isUnknown());
    }

    #[Test]
    public function returnExposesContainedObjectsButPreservesUnrelatedCells(): void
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

    #[Test]
    public function uncertifiedAllocationAndPropertyWriteAreRejected(): void
    {
        $state = self::analyse('$a = new A();', new HeapTransferPolicy());
        self::assertTrue($state->isInvalidated());

        $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...));
        $state = self::analyse('$a = new A(); $a->x = 1;', $policy);
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function unsupportedOperationsInvalidateEveryComponent(): void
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

    #[Test]
    public function scalarAssignmentAndReturnDoNotInventHeapRegions(): void
    {
        $state = self::analyse('$x = 1; $y = $x; return $y;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->points->pointsTo('$y')->mayBeNonHeap);
        self::assertSame([], $state->escapes->escapedRegions());
    }

    #[Test]
    public function unknownReturnSaturatesAllComponents(): void
    {
        $state = self::analyse('$a = new A(); return $unknown;');
        self::assertTrue($state->isInvalidated());
        self::assertTrue($state->escapes->isSaturated);
        self::assertTrue($state->heap->isSaturated);
    }

    #[Test]
    public function productJoinAndInvalidationAreStable(): void
    {
        $state = HeapFlowState::empty();
        $other = self::analyse('$x = 1;');
        self::assertTrue($other->join($other)->equivalent($other));
        self::assertTrue($state->join($other)->equivalent($other->join($state)));
        self::assertTrue($state->join($other->invalidate())->equivalent($other->invalidate()));
    }

    #[Test]
    public function certifiedScalarPropertyReadRecoversType(): void
    {
        $state = self::analyse('$a = new A(); $a->x = 1; $b = $a->x;', self::readPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->points->pointsTo('$b')->mayBeNonHeap);
        self::assertFalse($state->points->pointsTo('$b')->isUnknown);
    }

    #[Test]
    public function propertyReadRecoversObjectIdentityAndAllowsLaterWrite(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $a->child = $b; $c = $a->child; $c->x = false;', self::readPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertSame('b', $state->types->typeOf('$c')->exactClass());
        self::assertTrue($state->points->pointsTo('$b')->equivalent($state->points->pointsTo('$c')));
        $region = $state->points->uniqueObjectRegion('$b');
        self::assertNotNull($region);
        $cell = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'b');
        self::assertTrue($state->heap->read($cell)->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function propertyReadAfterBranchJoinRetainsMultipleTargets(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $c = new C(); if ($flag) { $a->child = $b; } else { $a->child = $c; } $d = $a->child;', self::readPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertSame(['b', 'c'], $state->types->typeOf('$d')->exactClasses());
        self::assertCount(2, $state->points->pointsTo('$d')->regions());
        self::assertNull($state->points->uniqueObjectRegion('$d'));
    }

    #[Test]
    public function strongOverwriteDropsPreviousPointsToFact(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $a->child = $b; $a->child = null; $c = $a->child;', self::readPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$c')->equivalent(AbstractType::of(Kind::Null_)));
        self::assertSame([], $state->points->pointsTo('$c')->regions());
        self::assertTrue($state->points->pointsTo('$c')->mayBeNonHeap);
        self::assertFalse($state->points->pointsTo('$c')->isUnknown);
    }

    #[Test]
    public function certifiedUntrackedCellDoesNotInventIdentity(): void
    {
        $state = self::analyse('$a = new A(); $b = $a->x;', self::readPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->isUnknown());
        self::assertTrue($state->points->pointsTo('$b')->isUnknown);
    }

    #[Test]
    public function readProofIsIndependentOfWriteProof(): void
    {
        $state = self::analyse('$a = new A(); $a->x = 1; $b = $a->x;');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function dynamicAndMultipleReceiverReadsRemainConservative(): void
    {
        foreach (['$b = $a->$name;', '$b = $a?->x;', 'if ($flag) { $a = new B(); } $b = $a->x;'] as $effect) {
            $state = self::analyse('$a = new A(); ' . $effect, self::readPolicy());
            self::assertTrue($state->isInvalidated(), $effect);
        }
    }

    #[Test]
    public function returningLoadedObjectExposesItsRegionNotItsFormerOwner(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $a->child = $b; $b->x = 1; $c = $a->child; return $c;', self::readPolicy());
        $a = $state->points->uniqueObjectRegion('$a');
        $b = $state->points->uniqueObjectRegion('$b');
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertFalse($state->escapes->mayEscape($a));
        self::assertTrue($state->escapes->mayEscape($b));
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $b, name: 'x', declaringClass: 'b'))->isUnknown());
        self::assertSame('b', $state->types->typeOf('$c')->exactClass());
    }

    #[Test]
    public function declaredInheritedPropertyUsesCanonicalParentStorage(): void
    {
        $policy = self::declaredPolicy('class A { public int $x; } class B extends A {}');
        $state = self::analyse('$a = new B(); $a->x = 1; $b = $a->x;', $policy);
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        $location = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function declaredOverrideUsesChildStorageAndCaseSensitiveName(): void
    {
        $policy = self::declaredPolicy('class A { public $x; } class B extends A { public $x; public $X; }');
        $state = self::analyse('$a = new B(); $a->x = 1; $a->X = false; $b = $a->x; $c = $a->X;', $policy);
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $region, name: 'x', declaringClass: 'b'))->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$c')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function declaredPropertyRejectsCoercionAndUninitializedRead(): void
    {
        $policy = self::declaredPolicy('class A { public int $x; }');
        self::assertTrue(self::analyse('$a = new A(); $a->x = "1";', $policy)->isInvalidated());
        self::assertTrue(self::analyse('$a = new A(); $b = $a->x;', $policy)->isInvalidated());
        self::assertTrue(self::analyse('$a = new A(); if ($flag) { $a->x = 1; } $b = $a->x;', $policy)->isInvalidated());
    }

    #[Test]
    public function declaredPropertyRejectsUnresolvedOrUnsafeStorage(): void
    {
        foreach ([
            'class A { private $x; }',
            'class A { protected $x; }',
            'class A { public static $x; }',
            'class A { public readonly int $x; }',
            'class A { public private(set) int $x; }',
            'class A { public int $x { get => 1; } }',
            'class A { public $y; }',
            'class A extends UnknownParent { public $x; }',
            'class A { use T; public $x; }',
            'class A { public $x; public function __set($name, $value) {} }',
            'class A { public function __construct(public int $x) {} }',
        ] as $declaration) {
            $policy = self::declaredPolicy($declaration);
            self::assertTrue(self::analyse('$a = new A(); $a->x = 1;', $policy)->isInvalidated(), $declaration);
        }
    }

    #[Test]
    public function declaredNullablePropertyAcceptsNullWithoutCoercion(): void
    {
        $policy = self::declaredPolicy('class A { public ?int $x; }');
        $state = self::analyse('$a = new A(); $a->x = null; $b = $a->x;', $policy);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Null_)));
    }

    #[Test]
    public function privatePropertySlotsRemainDistinctAcrossLexicalScopes(): void
    {
        $source = 'class A { private $x; } class B extends A { public $x; }';
        $index = self::propertyIndex($source);
        $parent = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'A'));
        $child = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'B'));
        $state = self::analyse('$a = new B(); $a->x = 1;', $parent);
        self::assertFalse($state->isInvalidated());
        $state = self::continueWith(source: '$a->x = false; $child = $a->x;', policy: $child, initial: $state);
        self::assertFalse($state->isInvalidated());
        $state = self::continueWith(source: '$parent = $a->x;', policy: $parent, initial: $state);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$parent')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$child')->equivalent(AbstractType::of(Kind::False_)));
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        $a = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'a');
        $b = MemoryLocation::property(region: $region, name: 'x', declaringClass: 'b');
        self::assertFalse($a->equivalent($b));
    }

    #[Test]
    public function protectedPropertyAcceptsRelatedScopesAndRejectsGlobal(): void
    {
        $index = self::propertyIndex('class A { protected $x; } class B extends A {} class Other {}');
        foreach (['A', 'B'] as $scope) {
            $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, $scope));
            $state = self::analyse('$a = new B(); $a->x = 1; $b = $a->x;', $policy);
            self::assertFalse($state->isInvalidated());
            self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Integer)));
        }

        foreach ([null, 'Other'] as $scope) {
            $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, $scope));
            self::assertTrue(self::analyse('$a = new B(); $a->x = 1;', $policy)->isInvalidated());
        }
    }

    #[Test]
    public function asymmetricPrivateSetSeparatesPublicReadFromWrite(): void
    {
        $index = self::propertyIndex('class A { public private(set) int $x; } class B extends A {}');
        $inside = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'A'));
        $outside = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index));
        $child = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'B'));
        $state = self::analyse('$a = new B(); $a->x = 1;', $inside);
        self::assertFalse($state->isInvalidated());
        $read = self::continueWith(source: '$b = $a->x;', policy: $outside, initial: $state);
        self::assertFalse($read->isInvalidated());
        self::assertTrue($read->types->typeOf('$b')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue(self::continueWith(source: '$a->x = 2;', policy: $outside, initial: $state)->isInvalidated());
        self::assertTrue(self::continueWith(source: '$a->x = 2;', policy: $child, initial: $state)->isInvalidated());
    }

    #[Test]
    public function asymmetricProtectedSetAllowsChildButNotCoercion(): void
    {
        $index = self::propertyIndex('class A { public protected(set) int $x; } class B extends A {}');
        $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'B'));
        self::assertFalse(self::analyse('$a = new B(); $a->x = 1; $b = $a->x;', $policy)->isInvalidated());
        self::assertTrue(self::analyse('$a = new B(); $a->x = "1";', $policy)->isInvalidated());
    }

    #[Test]
    public function contextDoesNotAuthorizeReadonlyOrHookedStorage(): void
    {
        foreach (['class A { public readonly int $x; }', 'class A { private int $x { get => 1; } }'] as $source) {
            $index = self::propertyIndex($source);
            $policy = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'A'));
            self::assertTrue(self::analyse('$a = new A(); $a->x = 1;', $policy)->isInvalidated());
        }
    }

    #[Test]
    public function privateReferenceUpdatesOnlySelectedSlot(): void
    {
        $index = self::propertyIndex('class A { private $x; } class B extends A { public $x; }');
        $parent = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'A'));
        $outside = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index));
        $state = self::analyse('$a = new B(); $a->x = 1;', $parent);
        $state = self::continueWith(source: '$a->x = true;', policy: $outside, initial: $state);
        $state = self::continueWith(source: '$ref =& $a->x; $ref = false; $p = $a->x;', policy: $parent, initial: $state);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::False_)));
        $state = self::continueWith(source: '$q = $a->x;', policy: $outside, initial: $state);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function declaredReferenceRequiresTrackedUntypedWritableSlot(): void
    {
        $index = self::propertyIndex('class A { private $x; public private(set) int $y; }');
        $inside = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index, 'A'));
        $outside = new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: DeclaredPropertyResolver::fromIndex($index));
        $initial = self::analyse('$a = new A();', $inside);
        self::assertTrue(self::continueWith(source: '$ref =& $a->x;', policy: $inside, initial: $initial)->isInvalidated());
        $state = self::continueWith(source: '$a->x = true; $a->y = 1;', policy: $inside, initial: $initial);
        self::assertFalse($state->isInvalidated());
        self::assertTrue(self::continueWith(source: '$ref =& $a->x;', policy: $outside, initial: $state)->isInvalidated());
        self::assertTrue(self::continueWith(source: '$ref =& $a->y;', policy: $inside, initial: $state)->isInvalidated());
        self::assertTrue(self::continueWith(source: '$ref =& $a->y;', policy: $outside, initial: $state)->isInvalidated());
    }

    #[Test]
    public function contextRejectsUnknownScope(): void
    {
        $index = self::propertyIndex('class A { public $x; }');
        $this->expectException(\InvalidArgumentException::class);
        DeclaredPropertyResolver::fromIndex($index, 'Missing');
    }

    private static function propertyIndex(string $source): NominalTypeIndex
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);

        return $index;
    }

    private static function continueWith(string $source, HeapTransferPolicy $policy, HeapFlowState $initial): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer(scopeId: 'continuation', policy: $policy, trackLocalReferences: true), initial: $initial);
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }

    private static function declaredPolicy(string $declarations): HeapTransferPolicy
    {
        $parsed = (new PhpParser())->parse('<?php ' . $declarations);
        self::assertFalse($parsed->hasErrors(), $declarations);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $resolver = DeclaredPropertyResolver::fromGlobalBlock($parsed->ast);
        self::assertNotNull($resolver);

        return new HeapTransferPolicy(allocationProof: self::allocationProof(...), declaredProperties: $resolver);
    }

    #[Test]
    public function summarizedScalarReturnPreservesUnrelatedHeap(): void
    {
        $state = self::analyse('$a = new A(); $a->x = 1; $b = \\flag(); $c = $a->x;', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$b')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        self::assertTrue($state->types->typeOf('$c')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function summarizedArgumentReturnPreservesObjectAndArrayIdentity(): void
    {
        $state = self::analyse('$a = new A(); $b = \\identity($a); $b->x = 1; $c = $a->x; $x = [true]; $y = \\identity($x); $y[0] = false; $z = $x[0];', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->points->pointsTo('$a')->equivalent($state->points->pointsTo('$b')));
        self::assertTrue($state->types->typeOf('$c')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$z')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function summarizedArgumentReturnRetainsKeyCandidates(): void
    {
        $state = self::analyse('$key = 0; $k = \\identity($key); $a = [true]; $x = $a[$k];', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertSame([0], $state->types->keyCandidates('$k'));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function summarizedReferenceWriteUpdatesOnlyAuthorizedLocal(): void
    {
        $state = self::analyse('$x = 1; $y = true; \\resetValue($x); $z = $x;', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$z')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
        self::assertNull($state->types->keyCandidates('$x'));
    }

    #[Test]
    public function summarizedEscapeInvalidatesOnlyReachableHeap(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $c = new C(); $a->child = $b; $b->x = 1; $c->x = 2; \\publish($a);', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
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

    #[Test]
    public function summarizedReturnExposesReturnedObject(): void
    {
        $state = self::analyse('$a = new A(); return \\identity($a);', self::summaryPolicy());
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$a');
        self::assertNotNull($region);
        self::assertTrue($state->escapes->mayEscape($region));
    }

    #[Test]
    public function summariesRejectUnknownIdentityArityAndUnsafeArguments(): void
    {
        foreach (['flag();', '\\flag(1);', '\\resetValue(1);', '\\resetValue(true);', '\\identity($unknown);', '\\identity(...$args);', '\\identity(value: 1);', '\\identity($x = 1);'] as $effect) {
            self::assertTrue(self::analyse($effect, self::summaryPolicy())->isInvalidated(), $effect);
        }
    }

    #[Test]
    public function summarizedExceptionEdgesRespectExplicitNoThrowCertificate(): void
    {
        $parsed = (new PhpParser())->parse('<?php \\flag();');
        self::assertFalse($parsed->hasErrors());
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $node = $parsed->ast->statements()[0];
        $initial = HeapFlowState::empty();
        $throwing = new PhpHeapTransfer('summary', self::summaryPolicy());
        $noThrow = new PhpHeapTransfer('summary', new HeapTransferPolicy(
            functionSummaryProof: static fn(FunctionCallNode $call): FunctionEffectSummary => new FunctionEffectSummary(
                parameters: [],
                returnType: AbstractType::of(Kind::True_),
                mayThrow: false,
            ),
        ));

        self::assertNull($noThrow->transfer(node: $node, input: $initial, edge: FlowEdgeKind::Exception));
        $exception = $throwing->transfer(node: $node, input: $initial, edge: FlowEdgeKind::Exception);
        self::assertInstanceOf(HeapFlowState::class, $exception);
        self::assertTrue($exception->isInvalidated());
    }

    #[Test]
    public function summarizedReferenceWriteRejectsExistingAliases(): void
    {
        $parsed = (new PhpParser())->parse('<?php \\resetValue($x);');
        self::assertFalse($parsed->hasErrors());
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $initial = HeapFlowState::empty()->assign(name: '$x', type: AbstractType::of(Kind::Integer), value: PointsToSet::nonHeap())->bindReference('$y', '$x');
        $domain = new PhpHeapTransfer('summary', self::summaryPolicy());
        $state = $domain->transfer(node: $parsed->ast->statements()[0], input: $initial, edge: FlowEdgeKind::Next);
        self::assertInstanceOf(HeapFlowState::class, $state);
        self::assertTrue($state->isInvalidated());
    }

    private static function summaryPolicy(): HeapTransferPolicy
    {
        return new HeapTransferPolicy(
            allocationProof: self::allocationProof(...),
            propertyProof: self::propertyProof(...),
            readProof: static fn(PropertyAccessNode $node, AbstractType $receiver): ?string => $receiver->exactClass(),
            functionSummaryProof: self::functionSummary(...),
        );
    }

    private static function functionSummary(FunctionCallNode $node): ?FunctionEffectSummary
    {
        $callee = $node->callee();

        if (!$callee instanceof NameNode) {
            return null;
        }

        return match (strtolower($callee->name())) {
            '\\flag' => new FunctionEffectSummary([], AbstractType::of(Kind::True_, Kind::False_)),
            '\\identity' => new FunctionEffectSummary(
                parameters: [new FunctionParameterEffect(AbstractType::unknown())],
                returnType: AbstractType::unknown(),
                returnArgument: 0,
            ),
            '\\resetvalue' => new FunctionEffectSummary(
                [new FunctionParameterEffect(AbstractType::of(Kind::Integer), AbstractType::of(Kind::False_))],
                AbstractType::of(Kind::Null_),
            ),
            '\\publish' => new FunctionEffectSummary(
                [new FunctionParameterEffect(accepted: AbstractType::of(Kind::Object_, Kind::Array_), exposes: true)],
                AbstractType::of(Kind::Null_),
            ),
            default => null,
        };
    }

    private static function readPolicy(): HeapTransferPolicy
    {
        return new HeapTransferPolicy(
            allocationProof: self::allocationProof(...),
            propertyProof: self::propertyProof(...),
            readProof: static fn(PropertyAccessNode $node, AbstractType $receiver): ?string => $receiver->exactClass(),
        );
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
