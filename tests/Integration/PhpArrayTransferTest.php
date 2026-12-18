<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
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

final class PhpArrayTransferTest extends TestCase
{
    #[Test]
    public function copyOnWriteLeavesOriginalArrayUnchanged(): void
    {
        $state = self::analyse('$a = [1]; $b = $a; $b[0] = false; $x = $a[0]; $y = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function stringAndIntegerKeysUsePhpNormalization(): void
    {
        $state = self::analyse('$a = [1 => 1]; $a[\'1\'] = false; $a[\'01\'] = "x"; $x = $a[1]; $y = $a[\'01\'];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::String_)));
    }

    #[Test]
    public function copiesPreserveContainedObjectIdentity(): void
    {
        $state = self::analyse('$o = new A(); $a = [$o]; $b = $a; $x = $b[0]; $x->v = 1; $b[0] = false; $y = $a[0];');
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$o');
        self::assertNotNull($region);
        self::assertTrue($state->points->pointsTo('$o')->equivalent($state->points->pointsTo('$y')));
        $location = MemoryLocation::property(region: $region, name: 'v', declaringClass: 'a');
        self::assertTrue($state->heap->read($location)->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function sameShapeBranchesJoinElementFacts(): void
    {
        $state = self::analyse('$a = [1]; if ($flag) { $a[0] = false; } $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function differentShapesRetainCommonKeysWithoutInventingPresence(): void
    {
        $state = self::analyse('$a = [1]; if ($flag) { $a[1] = false; } $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        $shape = $state->arrays->valueOf('$a');
        self::assertNotNull($shape);
        self::assertSame(ArrayKeyPresence::Required, $shape->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $shape->presence(1));
        self::assertSame(ArrayKeyPresence::Absent, $shape->presence(2));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue(self::analyse('$a = [1]; if ($flag) { $a[1] = false; } $x = $a[1];')->isInvalidated());
    }

    #[Test]
    public function overwritingOneLocalDiscardsOnlyItsSnapshot(): void
    {
        $state = self::analyse('$a = [1]; $b = $a; $a = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertNull($state->arrays->valueOf('$a'));
        self::assertNotNull($state->arrays->valueOf('$b'));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function returningArrayExposesContainedObjects(): void
    {
        $state = self::analyse('$a = new A(); $b = new B(); $a->x = 1; $b->x = 1; $c = [$a]; return $c;');
        self::assertFalse($state->isInvalidated());
        $a = $state->points->uniqueObjectRegion('$a');
        $b = $state->points->uniqueObjectRegion('$b');
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertTrue($state->escapes->mayEscape($a));
        self::assertFalse($state->escapes->mayEscape($b));
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $a, name: 'x', declaringClass: 'a'))->isUnknown());
        self::assertTrue($state->heap->read(MemoryLocation::property(region: $b, name: 'x', declaringClass: 'b'))->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function unsupportedArrayOperationsInvalidate(): void
    {
        foreach (['$b = $a[2];', '$a[$key] = 1;', '$a[] = 1;', '$b = [&$x];', '$b = [...$missing];', '$b =& $a;'] as $effect) {
            $state = self::analyse('$x = 1; $a = [1]; ' . $effect);
            self::assertTrue($state->isInvalidated(), $effect);
        }
    }

    #[Test]
    public function unpackingOrdinaryArrayWithoutReferenceOptIn(): void
    {
        $state = self::analyse('$a = [5 => 1]; $b = [...$a]; $b[0] = false; $x = $a[5]; $y = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function nestedLiteralAndExactPathRead(): void
    {
        $state = self::analyse('$a = [1, [false, [true]]]; $x = $a[1][0]; $y = $a[1][1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function nestedCopyAndExtractedSubarrayRemainIndependent(): void
    {
        $state = self::analyse('$a = [[1]]; $b = $a; $b[0][0] = false; $c = $a[0]; $c[0] = true; $x = $a[0][0]; $y = $b[0][0]; $z = $c[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$z')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function nestedValueInsertionAndSubarrayReplacement(): void
    {
        $state = self::analyse('$a = [1]; $b = [$a]; $b[0][0] = false; $b[1] = [true]; $x = $a[0]; $y = $b[0][0]; $z = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$z')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function nestedJoinRetainsCompatibleShapes(): void
    {
        $state = self::analyse('$a = [[1]]; if ($flag) { $a[0][0] = false; } $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
        self::assertTrue(self::analyse('$a = [[1]]; if ($flag) { $a[0][1] = true; } $x = $a[0][1];')->isInvalidated());
    }

    #[Test]
    public function nestedReturnExposesContainedObjects(): void
    {
        $state = self::analyse('$o = new A(); $a = [[$o]]; return $a;');
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$o');
        self::assertNotNull($region);
        self::assertTrue($state->escapes->mayEscape($region));
    }

    #[Test]
    public function nestedUnsupportedPathsAndDepthInvalidate(): void
    {
        foreach (['$a[0][$key] = false;', '$a[2][0] = false;', '$a[0][0][0] = false;'] as $effect) {
            self::assertTrue(self::analyse('$a = [[1]]; ' . $effect)->isInvalidated(), $effect);
        }

        $deep = str_repeat('[', 9) . '1' . str_repeat(']', 9);
        self::assertTrue(self::analyse('$a = ' . $deep . ';')->isInvalidated());
    }

    #[Test]
    public function shapeWriteMakesOptionalKeyRequiredAndPreservesCopy(): void
    {
        $state = self::analyse('$a = [1]; if ($flag) { $a[1] = true; } $b = $a; $b[1] = false; $x = $b[1];');
        self::assertFalse($state->isInvalidated());
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence(1));
        self::assertSame(ArrayKeyPresence::Required, $state->arrays->valueOf('$b')?->presence(1));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function nestedShapeRetainsCommonRequiredPath(): void
    {
        $state = self::analyse('$a = [[1]]; if ($flag) { $a[0][1] = false; } $x = $a[0][0]; $a[0][1] = true; $y = $a[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function optionalObjectIsIncludedInEscapeAnalysis(): void
    {
        $state = self::analyse('$o = new A(); $a = []; if ($flag) { $a[0] = $o; } return $a;');
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$o');
        self::assertNotNull($region);
        self::assertTrue($state->escapes->mayEscape($region));
    }

    #[Test]
    public function optionalShapeDoesNotInventUnpackOrder(): void
    {
        $state = self::analyse('$a = [1]; if ($flag) { $a[1] = false; } $b = [...$a];');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function issetPromotesOptionalAndPrunesAbsentRead(): void
    {
        $state = self::analyse('$a = []; if ($flag) { $a[0] = true; } if (isset($a[0])) { $x = $a[0]; }');
        self::assertFalse($state->isInvalidated());
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence(0));
        $state = self::analyse('$a = []; if (isset($a[0])) { $x = $a[0]; } $x = false;');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function issetDistinguishesNullFromMissing(): void
    {
        $state = self::analyse('$a = [null]; if (!isset($a[0])) { $x = $a[0]; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Null_)));
        $state = self::analyse('$a = [null]; if ($flag) { $a[0] = true; } if (isset($a[0])) { $x = $a[0]; } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function keyExistsPreservesNullAndRefinesNegativeEdge(): void
    {
        $state = self::analyse('$a = []; if ($flag) { $a[0] = null; } if (\array_key_exists(0, $a)) { $x = $a[0]; } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Null_, Kind::False_)));
        $state = self::analyse('$a = []; if ($flag) { $a[0] = true; } if (array_key_exists(0, $a)) { $x = $a[0]; } else { if (isset($a[0])) { $x = $a[0]; } $x = false; }', true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function emptyRefinesTruthyEdgeWithoutTreatingAllScalarsAsTruthy(): void
    {
        $state = self::analyse('$a = [false]; if ($flag) { $a[0] = true; } if (!empty($a[0])) { $x = $a[0]; } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        $state = self::analyse('$a = [0]; if (empty($a[0])) { $x = true; } else { $x = false; }');
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function nestedPresenceAndCopyIsolation(): void
    {
        $state = self::analyse('$a = [[]]; if ($flag) { $a[0][1] = true; } $b = $a; if (isset($a[0][1])) { $x = $a[0][1]; } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$b')?->read(0)?->array?->presence(1));
    }

    #[Test]
    public function unresolvedFunctionAndEffectfulOffsetsAreRejected(): void
    {
        self::assertTrue(self::analyse('$a = [1]; if (array_key_exists(0, $a)) { $x = $a[0]; }')->isInvalidated());
        self::assertTrue(self::analyse('$a = [1]; if (isset($a[$key])) { $x = $a[0]; }')->isInvalidated());
        self::assertTrue(self::analyse('$a = [1]; if (isset($a[0], $a[1])) { $x = $a[0]; }')->isInvalidated());
    }

    #[Test]
    public function dynamicSingletonKeyUsesExactReadAndWrite(): void
    {
        $state = self::analyse('$a = [1]; $key = 0; $copy = $key; $a[$copy] = false; $x = $a[$key];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function finiteDynamicReadJoinsEveryCandidate(): void
    {
        $state = self::analyse('$a = [true, 1]; $key = 0; if ($flag) { $key = 1; } $x = $a[$key];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::Integer)));
    }

    #[Test]
    public function finiteDynamicWriteJoinsAlternativesWithoutInventingPresence(): void
    {
        $state = self::analyse('$a = [true]; $key = 0; if ($flag) { $key = 1; } $a[$key] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence(1));
        self::assertNull($state->arrays->valueOf('$a')->orderedCells());
    }

    #[Test]
    public function finiteDynamicReadRejectsAbsentCandidate(): void
    {
        $state = self::analyse('$a = [true]; $key = 0; if ($flag) { $key = 1; } $x = $a[$key];');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function numericStringNormalizationAndDynamicPresence(): void
    {
        $state = self::analyse('$key = \'1\'; if ($flag) { $key = 1; } $a = [1 => true]; if (isset($a[$key])) { $x = $a[$key]; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function unknownAssignmentDiscardsKeyFact(): void
    {
        $state = self::analyse('$key = 0; $key = $unknown; $a = [true]; $x = $a[$key];');
        self::assertTrue($state->isInvalidated());
    }

    #[Test]
    public function nestedSingletonAndDynamicLiteralKey(): void
    {
        $state = self::analyse('$key = 0; $a = [$key => [true]]; $x = $a[$key][$key];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function candidateBudgetDiscardsFacts(): void
    {
        $source = '$key = 0; $a = [true];';

        for ($i = 1; $i <= 8; ++$i) {
            $source .= 'if ($flag) { $key = ' . $i . '; }';
        }

        self::assertTrue(self::analyse($source . '$x = $a[$key];')->isInvalidated());
    }

    #[Test]
    public function numericStringWithLeadingZeroRemainsDistinct(): void
    {
        $state = self::analyse('$key = \'01\'; if ($flag) { $key = \'1\'; } $a = [\'01\' => true, 1 => false]; $x = $a[$key];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function unknownIntegerWritePreservesStringKeyAndRequiredPresence(): void
    {
        $state = self::analyse('$a = [\'id\' => true, 0 => 1]; $keys = [0]; $key = $keys[0]; $a[$key] = false; $x = $a[\'id\']; $y = $a[0];');
        self::assertFalse($state->isInvalidated());
        $shape = $state->arrays->valueOf('$a');
        self::assertNotNull($shape);
        self::assertTrue($shape->isOpen());
        self::assertSame(ArrayKeyPresence::Required, $shape->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $shape->presence(99));
        self::assertSame(ArrayKeyPresence::Absent, $shape->presence('other'));
        self::assertNull($shape->orderedCells());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function unknownStringWriteIncludesNormalizedIntegerKeys(): void
    {
        $state = self::analyse('$a = [0 => true]; $keys = [\'x\']; $key = $keys[0]; $a[$key] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence('other'));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
    }

    #[Test]
    public function openShapeGuardMaterializesPossibleKey(): void
    {
        $state = self::analyse('$a = []; $keys = [0]; $key = $keys[0]; $a[$key] = true; if (isset($a[9])) { $x = $a[9]; } else { $x = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_, Kind::False_)));
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence(9));
    }

    #[Test]
    public function closedOpenJoinUsesFallbackForExplicitKey(): void
    {
        $state = self::analyse('$a = [0 => true]; $keys = [0]; $key = $keys[0]; if ($flag) { $a[$key] = false; } else { $a[9] = 1; }');
        self::assertFalse($state->isInvalidated());
        $shape = $state->arrays->valueOf('$a');
        self::assertNotNull($shape);
        self::assertSame(ArrayKeyPresence::Optional, $shape->presence(9));
        self::assertTrue($shape->readIfPresent(9)?->type->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    #[Test]
    public function exactWriteOverridesOpenFallbackAndCopyIsIndependent(): void
    {
        $state = self::analyse('$a = []; $keys = [0]; $key = $keys[0]; $a[$key] = false; $b = $a; $b[9] = true; $x = $b[9];');
        self::assertFalse($state->isInvalidated());
        self::assertSame(ArrayKeyPresence::Optional, $state->arrays->valueOf('$a')?->presence(9));
        self::assertSame(ArrayKeyPresence::Required, $state->arrays->valueOf('$b')?->presence(9));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function openShapeAdditionalObjectsEscape(): void
    {
        $state = self::analyse('$a = []; $keys = [0]; $key = $keys[0]; $o = new A(); $a[$key] = $o; return $a;');
        self::assertFalse($state->isInvalidated());
        $region = $state->points->uniqueObjectRegion('$o');
        self::assertNotNull($region);
        self::assertTrue($state->escapes->mayEscape($region));
    }

    #[Test]
    public function openShapeRejectsUnprovenReadAndUnpack(): void
    {
        $prefix = '$a = []; $keys = [0]; $key = $keys[0]; $a[$key] = true;';
        self::assertTrue(self::analyse($prefix . '$x = $a[9];')->isInvalidated());
        self::assertTrue(self::analyse($prefix . '$x = [...$a];')->isInvalidated());
    }

    #[Test]
    public function independentLiteralAssignmentEffectsAreCommitted(): void
    {
        $state = self::analyse('$a = [($x = true), ($y = 1)]; $p = $a[0]; $q = $a[1];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function dependentLiteralEffectsRequireOrderProof(): void
    {
        $source = '$x = true; $a = [$x, ($x = 1), $x]; $p = $a[0]; $q = $a[2];';
        self::assertTrue(self::analyse($source)->isInvalidated());
        $state = self::analyse(source: $source, proveOrder: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function overwrittenLiteralCellStillCommitsItsEffect(): void
    {
        $state = self::analyse('$a = [\'id\' => ($x = true), \'id\' => 1, ($y = false)]; $p = $a[\'id\']; $q = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$y')->equivalent(AbstractType::of(Kind::False_)));
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::Integer)));
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::False_)));
    }

    #[Test]
    public function nestedLiteralThreadsStateIntoLaterItems(): void
    {
        $state = self::analyse(source: '$a = [[($x = true)], $x]; $p = $a[0][0]; $q = $a[1];', proveOrder: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function literalUnpackObservesEarlierAssignmentAndReindexes(): void
    {
        $state = self::analyse(source: '$src = [1]; $a = [($src = [5 => true, \'id\' => false]), ...$src]; $p = $a[1]; $q = $a[\'id\'];', proveOrder: true);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::True_)));
        self::assertTrue($state->types->typeOf('$q')->equivalent(AbstractType::of(Kind::False_)));
        self::assertNotNull($state->arrays->valueOf('$src')?->read(5));
    }

    #[Test]
    public function outerAssignmentCommitsAfterLiteralEffects(): void
    {
        $state = self::analyse('$a = [($a = true)]; $p = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$a')->equivalent(AbstractType::of(Kind::Array_)));
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::True_)));
    }

    #[Test]
    public function literalAssignmentPreservesDynamicKeyFact(): void
    {
        $state = self::analyse('$a = [($key = 0)]; $p = $a[$key];');
        self::assertFalse($state->isInvalidated());
        self::assertSame([0], $state->types->keyCandidates('$key'));
        self::assertTrue($state->types->typeOf('$p')->equivalent(AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function literalEffectsRejectUnknownCallsAndMixedReferences(): void
    {
        self::assertTrue(self::analyse(source: '$a = [($x = true), f()];', proveOrder: true)->isInvalidated());
        self::assertTrue(self::analyse(source: '$x = true; $a = [&$x, ($x = false)];', proveOrder: true)->isInvalidated());
        self::assertTrue(self::analyse(source: '$key = 0; $a = [$key => ($key = 1)];', proveOrder: true)->isInvalidated());
    }

    private static function analyse(string $source, bool $proveNative = false, bool $proveOrder = false): HeapFlowState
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
            propertyProof: static fn(PropertyAccessNode $node, AbstractType $receiver, AbstractType $value): ?string => $receiver->exactClass(),
            arrayKeyExistsProof: $proveNative ? static fn(FunctionCallNode $node): bool
                => $node->callee() instanceof NameNode && $node->callee()->name() === 'array_key_exists' : null,
            literalOrderProof: $proveOrder ? static fn(): bool => true : null,
        );
        $states = DataFlowSolver::solve(graph: $graph, domain: new PhpHeapTransfer('array-fixture', $policy), initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
