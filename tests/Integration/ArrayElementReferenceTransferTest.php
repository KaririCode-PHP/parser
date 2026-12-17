<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Core\Semantic\DataFlowSolver;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
use PHPUnit\Framework\TestCase;

final class ArrayElementReferenceTransferTest extends TestCase
{
    public function testLocalWritesThroughReference(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $r = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testElementWritesThroughLocalReference(): void
    {
        $state = self::analyse('$a = [1]; $r = 2; $a[0] =& $r; $a[0] = false;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
    }

    public function testTwoArraysShareReference(): void
    {
        $state = self::analyse('$a = [1]; $b = [2]; $b[0] =& $a[0]; $b[0] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testCopySharesOnlyReferenceElements(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $b[0] = false; $b[1] = true; $x = $a[0]; $y = $a[1]; $z = $b[1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::True_);
    }

    public function testCopyBeforeReferenceCreationRemainsIndependent(): void
    {
        $state = self::analyse('$a = [1]; $b = $a; $r =& $a[0]; $r = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testLoneReferenceIsCopiedByValue(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; unset($r); $b = $a; $b[0] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testUnsetElementPreservesRemainingReference(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; unset($a[0]); $a[0] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::Integer);
        self::assertType($state, '$x', Kind::False_);
    }

    public function testRebindingDoesNotWriteFormerGroup(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $s = true; $a[0] =& $s; $a[0] = false;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::Integer);
        self::assertType($state, '$s', Kind::False_);
    }

    public function testDeferredSeparationInvalidatesAliasRemoval(): void
    {
        foreach (['unset($r);', '$s = 2; $r =& $s;', 'unset($a[0]);', '$a = [2];'] as $effect) {
            $state = self::analyse('$a = [1]; $r =& $a[0]; $b = $a; ' . $effect . ' $b[0] = false;');
            self::assertTrue($state->isInvalidated(), $effect);
        }
    }

    public function testWeakUpdateAcrossMatchingReferenceLayouts(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $s = 2; if ($flag) { $r =& $s; } $r = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    public function testUnsupportedReferenceEffectsInvalidate(): void
    {
        foreach ([
            '$a = [1]; $r =& $a[$key];',
            '$a = [1]; $r =& $a[2];',
            '$a = [1]; $b =& $a; $r =& $a[0];',
            '$a = [1]; $r =& $a[0]; $r = [2];',
            '$a = [1]; $r =& $a[0]; return $a;',
            '$a = [1]; if ($flag) { $r =& $a[0]; }',
            '$a = [1]; $r =& $a[0]; $s = 2; if ($flag) { $r =& $s; } $b = $a;',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testNormalizedIntegerStringOffset(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $a[\'0\'] = false;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
    }

    public function testReferencesRemainOptIn(): void
    {
        self::assertTrue(self::analyse('$a = [1]; $r =& $a[0];', false)->isInvalidated());
    }

    public function testJoinIgnoresReferenceRegistrationOrder(): void
    {
        $source = '$a = [1]; $b = [2]; if ($flag) { $r =& $a[0]; $s =& $b[0]; } '
            . 'else { $s =& $b[0]; $r =& $a[0]; } $r = false; $s = true; $x = $a[0]; $y = $b[0];';
        $state = self::analyse($source);
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testJoinIgnoresReferenceRegistrationOrderWithinArray(): void
    {
        $source = '$a = [1, 2]; if ($flag) { $r =& $a[0]; $s =& $a[1]; } '
            . 'else { $s =& $a[1]; $r =& $a[0]; } $r = false; $s = true; $x = $a[0]; $y = $a[1];';
        $state = self::analyse($source);
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testDirectReferenceOffsetWriteSeparatesBeforeAliasRemoval(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $b = $a; $b[0] = false; unset($r); $a[0] = true; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::True_);

        $a = [1];
        $r = & $a[0];
        $b = $a;
        $b[0] = false;
        unset($r);
        $a[0] = true;
        self::assertNativeFirstElement($b, true);
    }

    public function testDirectOrdinaryOffsetWriteAlsoSeparates(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $b[1] = true; unset($r); $a[0] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);

        $a = [1, 2];
        $r = & $a[0];
        $b = $a;
        $b[1] = true;
        unset($r);
        $a[0] = false;
        self::assertNativeFirstElement($b, false);
    }

    public function testIndirectWriteDoesNotSeparateBacking(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $b = $a; $r = false; unset($r); $b[0] = true;');
        self::assertTrue($state->isInvalidated());
    }

    public function testThreeCopiesRequireSeparationOfAllPendingPairs(): void
    {
        $prefix = '$a = [1, 2]; $r =& $a[0]; $b = $a; $c = $b; $b[1] = true;';
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
        $state = self::analyse($prefix . '$c[1] = false; unset($r); $a[0] = true; $x = $c[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testJoinRetainsPossiblePendingCopy(): void
    {
        $prefix = '$a = [1, 2]; $r =& $a[0]; $b = $a;';
        self::assertTrue(self::analyse($prefix . 'if ($flag) { $b[1] = true; } unset($r);')->isInvalidated());
        $state = self::analyse($prefix . 'if ($flag) { $a[1] = true; } else { $b[1] = false; } unset($r); $b[0] = true; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testRebindingAndElementDetachAfterSeparation(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $b[1] = true; $s = 3; $r =& $s; unset($a[0]); $a[0] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testUnrelatedAliasRemovalWhileCopyIsPending(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $b = $a; $u = 1; $v =& $u; unset($v); $v = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->hasSharedCopies());
        self::assertType($state, '$u', Kind::Integer);
        self::assertType($state, '$v', Kind::False_);
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testUnrelatedArrayElementCanDetachWhileCopyIsPending(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $b = $a; $c = [2]; $s =& $c[0]; unset($c[0]); $c[0] = false;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$s', Kind::Integer);
        self::assertTrue($state->arrays->hasSharedCopies());
    }

    public function testWholeArrayReplacementPreservesFormerAliases(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $s =& $a[1]; $a = [false]; $r = true; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::True_);
        self::assertType($state, '$s', Kind::Integer);
        self::assertType($state, '$x', Kind::False_);
        self::assertSame([], $state->arrays->referenceLayouts());
    }

    public function testWholeArrayUnsetPreservesAliasesAndReusedSlotIsFresh(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; unset($a); $a = [true]; $s =& $a[0]; $s = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::Integer);
        self::assertType($state, '$x', Kind::False_);
    }

    public function testReplacingSeparatedArrayKeepsOtherCopyReference(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $b[1] = true; $a = false; $r = true; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$a', Kind::False_);
        self::assertType($state, '$x', Kind::True_);
    }

    public function testCrossOwnerAliasToPendingGroupBlocksRelease(): void
    {
        $prefix = '$a = [1]; $c = [2]; $c[0] =& $a[0]; $b = $a;';
        foreach (['unset($c[0]);', '$c = [true];', 'unset($c);', '$s = true; $c[0] =& $s;'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testReferenceCreationOnPendingOwnerIsConservative(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $s =& $b[1];');
        self::assertTrue($state->isInvalidated());
    }

    public function testUnsupportedNestedReferenceOperationsRemainConservative(): void
    {
        foreach ([
            '$a = [[1]]; $r =& $a[0];',
            '$a = [[1]]; $r =& $a[0][0]; return $a;',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testNestedReferenceUpdatesInBothDirections(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $r = false; $x = $a[0][0]; $a[0][0] = true; $a[0][1] = false; $y = $a[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$r', Kind::True_);
        self::assertType($state, '$y', Kind::False_);
    }

    public function testNestedReferencesBetweenOwners(): void
    {
        $state = self::analyse('$a = [[1]]; $b = [[2]]; $b[0][0] =& $a[0][0]; $a[0][0] = false; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testNestedKeyNormalizationAndPriorCopy(): void
    {
        $state = self::analyse('$a = [[1]]; $b = $a; $r =& $a[\'0\'][0]; $a[0][\'0\'] = false; $x = $r; $y = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
    }

    public function testNestedReferenceJoinAndWeakWrite(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; $s = 2; if ($flag) { $r =& $s; } $r = false; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->types->typeOf('$x')->equivalent(AbstractType::of(Kind::Integer, Kind::False_)));
    }

    public function testNestedReferenceLocalDetach(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; unset($r); $r = false; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testNestedLeafUnsetPreservesOldReferenceAndFreshSlot(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $s =& $a[0][1]; unset($a[0][0]); $a[0][0] = true; $t =& $a[0][0]; $t = false; $s = true; $x = $a[0][0]; $y = $a[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::Integer);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testNestedSubtreeUnsetPreservesSiblingAndExternalAliases(): void
    {
        $state = self::analyse('$a = [[1, 2], [3]]; $r =& $a[0][0]; $s =& $a[0][1]; $t =& $a[1][0]; unset($a[0]); $r = false; $t = true; $x = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$s', Kind::Integer);
        self::assertType($state, '$x', Kind::True_);
        self::assertNull($state->arrays->valueOf('$a')?->read(0));
    }

    public function testNestedSubtreeReplacementRetiresOnlyDescendants(): void
    {
        $state = self::analyse('$a = [[1], [2]]; $r =& $a[0][0]; $s =& $a[1][0]; $a[0] = [true]; $r = false; $s = false; $x = $a[0][0]; $y = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertType($state, '$y', Kind::False_);
    }

    public function testNestedOwnerDiscardRetainsExternalAlias(): void
    {
        foreach (['unset($a);', '$a = [];', '$a = false;'] as $effect) {
            $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; ' . $effect . ' $r = true;');
            self::assertFalse($state->isInvalidated(), $effect);
            self::assertType($state, '$r', Kind::True_);
            self::assertSame([], $state->arrays->referenceLayouts());
        }
    }

    public function testNestedRemovalKeepsCrossOwnerReferenceAlive(): void
    {
        $state = self::analyse('$a = [[1]]; $b = [[2]]; $b[0][0] =& $a[0][0]; $r =& $a[0][0]; unset($a[0]); $r = false; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testNestedRemovalNormalizesPrefixWithoutConfusingDistinctKeys(): void
    {
        $state = self::analyse('$a = [0 => [1], \'00\' => [2]]; $r =& $a[0][0]; $s =& $a[\'00\'][0]; unset($a[\'0\']); $r = false; $s = true; $x = $a[\'00\'][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertNull($state->arrays->valueOf('$a')?->read(0));
    }

    public function testNestedReferenceRetirementRejectsPendingCrossOwnerGroup(): void
    {
        $prefix = '$a = [1]; $c = [[2]]; $c[0][0] =& $a[0]; $b = $a;';
        foreach (['unset($c[0][0]);', '$c[0] = [true];', 'unset($c);'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testNestedCopyPreservesLiveReferenceAndSeparatesOrdinaryValues(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = $a; $b[0][1] = true; $b[0][0] = false; $x = $a[0][0]; $y = $a[0][1]; $z = $b[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::True_);
        self::assertFalse($state->arrays->mayShareBacking('$a', '$b'));
    }

    public function testNestedCopyChainsShareLiveCells(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; $b = $a; $c = $b; $r = false; $x = $c[0][0]; $c[0][0] = true; $y = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
        self::assertFalse($state->arrays->mayShareBacking('$a', '$c'));
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
    }

    public function testNestedCopyDoesNotDischargeSiblingBacking(): void
    {
        $prefix = '$a = [[1, 2], [3]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true; $b[0][0] = false;';
        foreach (['unset($s);', 'unset($a);', '$b[1] = [true];', '$t =& $b[1][0];'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testNestedCopyRequiresDefiniteLiveAliases(): void
    {
        foreach ([
            '$a = [[1]]; $r =& $a[0][0]; unset($r); $b = $a;',
            '$a = [[1]]; $r =& $a[0][0]; $s = 2; if ($flag) { $r =& $s; } $b = $a;',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testNestedCopyAllowsIndependentAliasChanges(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; $b = $a; $u = 2; $v =& $u; unset($v); $v = false; $r = true; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$u', Kind::Integer);
        self::assertType($state, '$v', Kind::False_);
        self::assertType($state, '$x', Kind::True_);
    }

    public function testNestedCopyRejectsExtractionAndReturn(): void
    {
        $prefix = '$a = [[1]]; $r =& $a[0][0]; $b = $a;';
        foreach (['$c = $b[0];', 'return $b;', '$c = [$b];'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testNestedSeparationAllowsRetirementOfSeparatedGroupOnly(): void
    {
        $state = self::analyse('$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true; unset($r); $a[0][0] = false; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$a'));
    }

    public function testNestedAllReferenceParentsSeparatedAllowOwnerDiscard(): void
    {
        $state = self::analyse('$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true; $b[1][1] = false; unset($r); unset($s); unset($a); $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testNestedIndirectWriteDoesNotSeparateBacking(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; $b = $a; $r = false; unset($r);');
        self::assertTrue($state->isInvalidated());
    }

    public function testNestedBranchSeparationRequiresProofOnEveryPath(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = $a;';
        self::assertTrue(self::analyse($prefix . 'if ($flag) { $b[0][1] = true; } unset($r);')->isInvalidated());
        $state = self::analyse($prefix . 'if ($flag) { $a[0][1] = true; } else { $b[0][1] = false; } unset($r); $b[0][0] = true; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testNestedDeepWriteSeparatesAncestorsButNotSiblingParents(): void
    {
        $state = self::analyse('$a = [[[1, 2]], [[3]]]; $r =& $a[0][0][0]; $s =& $a[1][0][0]; $b = $a; $b[0][0][1] = true; unset($r); $a[0][0][0] = false; $x = $b[0][0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testUnifiedReferencesAtDifferentDepthsShareUpdates(): void
    {
        $state = self::analyse('$a = [1, [2]]; $r =& $a[0]; $s =& $a[1][0]; $r = false; $a[1][0] = true; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$s', Kind::True_);
    }

    public function testUnifiedCopySeparatesRootWithoutDischargingSibling(): void
    {
        $prefix = '$a = [1, [2], [3]]; $r =& $a[0]; $s =& $a[1][0]; $t =& $a[2][0]; $b = $a;';
        $state = self::analyse($prefix . ' $b[1][0] = false; unset($r); unset($s); $a[0] = true; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$a'));
        self::assertTrue(self::analyse($prefix . ' $b[1][0] = false; unset($t);')->isInvalidated());
    }

    public function testUnifiedRootWriteDoesNotSeparateNestedBacking(): void
    {
        $prefix = '$a = [1, [2]]; $r =& $a[0]; $s =& $a[1][0]; $b = $a; $b[0] = false;';
        self::assertFalse(self::analyse($prefix . 'unset($r);')->isInvalidated());
        self::assertTrue(self::analyse($prefix . 'unset($s);')->isInvalidated());
    }

    public function testUnifiedLayoutSupportsSubtreeReplacementAndFreshSlot(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $a[1] = [2]; $s =& $a[1][0]; $a[1] = [true]; $s = false; $r = true; $x = $a[1][0]; $y = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testUnifiedLayoutJoinIgnoresDepthRegistrationOrder(): void
    {
        $state = self::analyse('$a = [1, [2]]; if ($flag) { $r =& $a[0]; $s =& $a[1][0]; } else { $s =& $a[1][0]; $r =& $a[0]; } $r = false; $s = true; $x = $a[0]; $y = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testSelectiveReplacementPreservesPendingSibling(): void
    {
        $state = self::analyse('$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true; $b[0] = [false]; $r = true; $x = $a[0][0]; $y = $b[0][0]; $z = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertType($state, '$y', Kind::False_);
        self::assertType($state, '$z', Kind::Integer);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testSelectiveUnsetRetiresOnlySeparatedDescendants(): void
    {
        $state = self::analyse('$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true; unset($b[0]); $r = false; $x = $a[0][0]; $y = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertNull($state->arrays->valueOf('$b')?->read(0));
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testUntrackedSubtreeEditsDoNotRetireSharedReferences(): void
    {
        $state = self::analyse('$a = [1, [2], [3]]; $r =& $a[0]; $s =& $a[1][0]; $b = $a; $b[2] = [false]; unset($b[2]); $r = true; $x = $b[0]; $y = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testSelectiveLifecycleChecksPendingGroupBeforeSeparation(): void
    {
        $prefix = '$a = [[1], [2]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a;';
        foreach (['unset($b[0][0]);', 'unset($b[0]);', '$b[0] = [true];'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testMissingUnsetDoesNotProveBackingSeparation(): void
    {
        $prefix = '$a = [[1]]; $r =& $a[0][0]; $b = $a; unset($b[0][9]);';
        $state = self::analyse($prefix);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
    }

    public function testSelectiveLifecycleKeepsCrossOwnerPendingAliasesProtected(): void
    {
        $prefix = '$a = [[1], [2]]; $r =& $a[0][0]; $s =& $a[1][0]; $c = [[3]]; $c[0][0] =& $a[1][0]; $b = $a; $b[0][0] = false;';
        self::assertTrue(self::analyse($prefix . 'unset($c[0]);')->isInvalidated());
        self::assertTrue(self::analyse($prefix . '$c[0] = [true];')->isInvalidated());
    }

    public function testExtractedReferenceSubarrayRemapsAndSharesOnlyLiveCells(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $b[1] = true; $b[0] = false; $x = $a[0][0]; $y = $a[0][1]; $z = $b[1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::True_);
        self::assertFalse($state->arrays->mayShareBacking('$a', '$b'));
    }

    public function testExtractionRebasesDeepReferencePaths(): void
    {
        $state = self::analyse('$a = [[[1]]]; $r =& $a[0][0][0]; $b = $a[0]; $r = false; $x = $b[0][0]; $b[0][0] = true; $y = $a[0][0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testExtractionOfUnrelatedSubtreeIsIndependent(): void
    {
        $state = self::analyse('$a = [[1], [2]]; $r =& $a[0][0]; $b = $a[1]; $b[0] = false; $x = $a[1][0]; $y = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testExtractionRetainsOnlyReferencesUnderSelectedPrefix(): void
    {
        $state = self::analyse('$a = [0 => [1], \'00\' => [2]]; $r =& $a[0][0]; $s =& $a[\'00\'][0]; $b = $a[\'0\']; unset($s); $b[0] = false; $x = $a[\'00\'][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$r', Kind::False_);
        self::assertSame([], $state->arrays->pendingReferenceSlots('$a'));
    }

    public function testExtractionPendingGroupsProtectAliasRetirement(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $r = false;';
        foreach (['unset($r);', 'unset($b[0]);', 'unset($a[0]);'] as $effect) {
            self::assertTrue(self::analyse($prefix . $effect)->isInvalidated(), $effect);
        }
    }

    public function testExtractionRequiresLiveAndUnambiguousReferences(): void
    {
        foreach ([
            '$a = [[1]]; $r =& $a[0][0]; unset($r); $b = $a[0];',
            '$a = [[1]]; $r =& $a[0][0]; $s = 2; if ($flag) { $r =& $s; } $b = $a[0];',
            '$a = [[1]]; $r =& $a[0][0]; $a = $a[0];',
            '$a = [[1]]; $r =& $a[0][0]; $b = $a; $c = $b[0];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testCrossPathDestinationWriteAllowsAliasRetirement(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $b[1] = true; unset($r); $a[0][0] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testCrossPathSourceWriteAllowsAliasRetirement(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $a[0][1] = true; unset($r); $b[0] = false; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testCrossPathSiblingParentsRemainPending(): void
    {
        $prefix = '$a = [[[1, 2], [3, 4]]]; $r =& $a[0][0][0]; $s =& $a[0][1][0]; $b = $a[0]; $b[0][1] = true;';
        $state = self::analyse($prefix . 'unset($r); $a[0][0][0] = false; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
        self::assertTrue(self::analyse($prefix . 'unset($s);')->isInvalidated());
    }

    public function testCrossPathJoinRequiresSeparationOnEveryBranch(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0];';
        self::assertTrue(self::analyse($prefix . 'if ($flag) { $b[1] = true; } unset($r);')->isInvalidated());
        $state = self::analyse($prefix . 'if ($flag) { $b[1] = true; } else { $a[0][1] = false; } unset($r); $b[0] = true; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testCrossPathRetirementAllowsFurtherCopiesAfterSeparation(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $b[1] = true; $c = $b; $c[1] = false; unset($r); $c[0] = true; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testCrossPathSharingQueryDistinguishesIndependentExtractions(): void
    {
        $state = self::analyse('$a = [[1]]; $r =& $a[0][0]; $b = $a[0]; $c = [[2]]; $s =& $c[0][0]; $d = $c[0];');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue($state->arrays->mayShareBacking('$c', '$d'));
        self::assertFalse($state->arrays->mayShareBacking('$a', '$d'));
    }

    public function testRegistrationInUntrackedSiblingWhileNestedBackingIsPending(): void
    {
        $state = self::analyse('$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $b = $a; $s =& $b[1][0]; $s = false; $r = true; $x = $a[1][0]; $y = $b[1][0]; $z = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertType($state, '$z', Kind::True_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testRegistrationInSeparatedParentWhileSiblingIsPending(): void
    {
        $prefix = '$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = $a; $b[0][1] = true;';
        $state = self::analyse($prefix . ' $t =& $b[0][1]; $t = false; unset($t); $x = $a[0][1]; $y = $b[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
        self::assertTrue(self::analyse($prefix . ' $t =& $b[1][1];')->isInvalidated());
    }

    public function testRegistrationAtRootWhileNestedParentIsPending(): void
    {
        $state = self::analyse('$a = [1, [2]]; $r =& $a[1][0]; $b = $a; $s =& $b[0]; $s = false; $x = $a[0]; $y = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testRegistrationInNestedParentWhileRootIsPending(): void
    {
        $state = self::analyse('$a = [1, [2]]; $r =& $a[0]; $b = $a; $s =& $b[1][0]; $s = false; $x = $a[1][0]; $y = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
    }

    public function testRegistrationRespectsCrossDepthBackingAndIndependentSibling(): void
    {
        $prefix = '$a = [[1, 2], [3]]; $r =& $a[0][0]; $b = $a[0];';
        self::assertTrue(self::analyse($prefix . ' $s =& $b[1];')->isInvalidated());
        self::assertTrue(self::analyse($prefix . ' $s =& $a[0][1];')->isInvalidated());
        $state = self::analyse($prefix . ' $s =& $a[1][0]; $s = false; $x = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
    }

    public function testRegistrationDoesNotBypassPendingAliasGroupGuard(): void
    {
        $prefix = '$a = [[1], [2]]; $r =& $a[0][0]; $b = $a;';
        self::assertTrue(self::analyse($prefix . ' $b[1][0] =& $r;')->isInvalidated());
        self::assertTrue(self::analyse($prefix . ' $r =& $b[1][0];')->isInvalidated());
    }

    public function testRegistrationRequiresParentSeparationOnAllPaths(): void
    {
        $prefix = '$a = [[1, 2], [3]]; $r =& $a[0][0]; $b = $a;';
        self::assertTrue(self::analyse($prefix . ' if ($flag) { $b[0][1] = true; } $s =& $b[0][1];')->isInvalidated());
        $state = self::analyse($prefix . ' if ($flag) { $a[0][1] = true; } else { $b[0][1] = false; } $s =& $b[0][1]; $s = true; $x = $b[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testInsertReferenceArrayPreservesSharedAndOrdinaryCells(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = [[3]]; $b[0] = $a; $b[0][1] = true; $b[0][0] = false; $x = $a[0]; $y = $a[1]; $z = $b[0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::True_);
        self::assertFalse($state->arrays->mayShareBacking('$a', '$b'));
    }

    public function testInsertExtractedSubarrayRebasesBothPaths(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = [[[]]]; $b[0][0] = $a[0]; $a[0][1] = true; unset($r); $b[0][0][0] = false; $x = $a[0][0]; $y = $b[0][0][1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testInsertionRetiresReplacedReferencesAndPreservesSiblings(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $b = [[2], [3]]; $s =& $b[0][0]; $t =& $b[1][0]; $b[0] = $a; $s = true; $t = false; $r = false; $x = $b[0][0]; $y = $b[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$s', Kind::True_);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::False_);
    }

    public function testInsertionProtectsPendingBackingUntilDirectWrite(): void
    {
        $prefix = '$a = [1, 2]; $r =& $a[0]; $b = [[]]; $b[0] = $a;';
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
        $state = self::analyse($prefix . '$b[0][1] = true; unset($r); $a[0] = false; $x = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
    }

    public function testInsertionProtectsIndependentNestedParents(): void
    {
        $prefix = '$a = [[1, 2], [3, 4]]; $r =& $a[0][0]; $s =& $a[1][0]; $b = []; $b[0] = $a; $b[0][0][1] = true;';
        $state = self::analyse($prefix . 'unset($r); $a[0][0] = false; $x = $b[0][0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
        self::assertTrue(self::analyse($prefix . 'unset($s);')->isInvalidated());
    }

    public function testInsertionRejectsUnsupportedOwnershipAndReferenceGroups(): void
    {
        foreach ([
            '$a = [1]; $r =& $a[0]; $a[1] = $a;',
            '$a = [1]; $r =& $a[0]; unset($r); $b = []; $b[0] = $a;',
            '$a = [1]; $r =& $a[0]; $b = $a; $c = []; $c[0] = $a;',
            '$a = [1]; $r =& $a[0]; $b = [2]; $s =& $b[0]; $b[0] = $a;',
            '$a = [1]; $r =& $a[0]; $b = []; $b[0][0] = $a;',
            '$a = [1]; $b = [[2]]; $b[0][0] =& $a[0]; $b[0] = $a;',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testInsertionWithReferenceFreeSourceSubtreeKeepsValueSemantics(): void
    {
        $state = self::analyse('$a = [[1], [2]]; $r =& $a[0][0]; $b = []; $b[0] = $a[1]; $b[0][0] = false; $x = $a[1][0]; $y = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testUnifiedBackingCopiesExtractedRootWithoutLosingOriginalParent(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $c = $b; $b[1] = true;';
        $state = self::analyse($prefix);
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->mayShareBacking('$a', '$c'));
        self::assertFalse($state->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
        $state = self::analyse($prefix . '$c[1] = false; unset($r); $a[0][0] = true; $x = $c[0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testUnifiedBackingCopiesInsertedNestedParent(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = []; $b[0] = $a; $c = $b; $c[0][1] = true; $b[0][1] = false; unset($r); $a[0] = true; $x = $c[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->hasSharedCopies());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testUnifiedBackingJoinPreservesCrossPathPossibleSharing(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = $a[0]; $c = $b;';
        $state = self::analyse($prefix . 'if ($flag) { $b[1] = true; } else { $c[1] = false; }');
        self::assertFalse($state->isInvalidated());
        self::assertTrue($state->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue($state->arrays->mayShareBacking('$a', '$c'));
        self::assertTrue(self::analyse($prefix . 'if ($flag) { $b[1] = true; } else { $c[1] = false; } unset($r);')->isInvalidated());
    }

    public function testUnifiedBackingSeparationKeepsUnrelatedPhysicalGroups(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $c = [[3, 4]]; $s =& $c[0][0]; $d = $c[0]; $b[1] = true; unset($r);');
        self::assertFalse($state->isInvalidated());
        self::assertFalse($state->arrays->mayShareBacking('$a', '$b'));
        self::assertTrue($state->arrays->mayShareBacking('$c', '$d'));
        self::assertFalse($state->arrays->mayShareBacking('$a', '$d'));
    }

    public function testReferenceLiteralCopiesMixedOrdinaryAndSharedValues(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = [$a, 3]; $b[0][0] = false; $b[0][1] = true; $x = $a[0]; $y = $a[1]; $z = $b[1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::Integer);
    }

    public function testRepeatedLiteralOperandsTrackSeparatePhysicalParents(): void
    {
        $prefix = '$a = [1, 2]; $r =& $a[0]; $b = [$a, $a]; $b[0][1] = true;';
        $state = self::analyse($prefix);
        self::assertFalse($state->isInvalidated());
        self::assertCount(1, $state->arrays->pendingReferenceSlots('$b'));
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
        $state = self::analyse($prefix . '$b[1][1] = false; unset($r); $b[0][0] = true; $x = $b[1][0]; $y = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
        self::assertType($state, '$y', Kind::True_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testNestedLiteralRebasesProjectedSource(): void
    {
        $state = self::analyse('$a = [[1, 2]]; $r =& $a[0][0]; $b = [\'x\' => [$a[0]]]; $b[\'x\'][0][1] = true; unset($r); $b[\'x\'][0][0] = false; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testLiteralWithIndependentSourceGroups(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; $c = [2]; $s =& $c[0]; $b = [$a, $c]; $b[0][0] = false; $x = $c[0]; $y = $r;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$y', Kind::False_);
        self::assertTrue($state->arrays->mayShareBacking('$b', '$c'));
        self::assertFalse($state->arrays->mayShareBacking('$a', '$c'));
    }

    public function testReferenceLiteralRejectsUnsupportedInputs(): void
    {
        foreach ([
            '$a = [1]; $r =& $a[0]; $a = [$a];',
            '$a = [1]; $r =& $a[0]; unset($r); $b = [$a];',
            '$a = [1]; $r =& $a[0]; $b = $a; $c = [$b];',
            '$a = [1]; $r =& $a[0]; $b = [0 => $a, \'0\' => $a];',
            '$a = [1]; $r =& $a[0]; $b = [0 => $a, $a];',
            '$a = [1]; $r =& $a[0]; $b = [2]; $s =& $b[0]; $b = [$a];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testLiteralWithReferenceFreeProjectionRemainsIndependent(): void
    {
        $state = self::analyse('$a = [[1], [2]]; $r =& $a[0][0]; $b = [$a[1]]; $b[0][0] = false; $x = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testExplicitLiteralReferenceWritesInBothDirections(): void
    {
        $state = self::analyse('$r = 1; $a = [&$r]; $a[0] = false; $x = $r; $r = true; $y = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testExplicitLiteralRepeatedAndNestedReferences(): void
    {
        $state = self::analyse('$r = 1; $a = [&$r, [$r, &$r]]; $a[1][1] = false; $x = $a[0]; $y = $a[1][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
    }

    public function testExplicitLiteralReferencesExistingNestedArrayElement(): void
    {
        $state = self::analyse('$a = [[1]]; $b = [\'x\' => &$a[0][0]]; $b[\'x\'] = false; $x = $a[0][0]; $a[0][0] = true; $y = $b[\'x\'];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testExplicitLiteralCopyAndSeparationReuseBackingDomain(): void
    {
        $state = self::analyse('$r = 1; $a = [&$r, 2]; $b = $a; $b[1] = true; unset($r); $a[0] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testExplicitLiteralRejectsUnsupportedSources(): void
    {
        foreach ([
            '$a = [&$missing];',
            '$r = [1]; $a = [&$r];',
            '$r = 1; $r = [&$r];',
            '$a = [1]; $a = [&$a[0]];',
            '$r = 1; $a = [0 => &$r, \'0\' => &$r];',
            '$a = [1]; $r =& $a[0]; $b = $a; $c = [&$r];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }

        self::assertTrue(self::analyse('$r = 1; $a = [&$r];', false)->isInvalidated());
    }

    public function testUnpackingReindexesNumericKeysAndRetainsStringKeys(): void
    {
        $state = self::analyse('$a = [5 => false, \'x\' => true, 2 => 3]; $b = [8 => true, ...$a, false]; $x = $b[9]; $y = $b[10]; $z = $b[11]; $s = $b[\'x\'];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::Integer);
        self::assertType($state, '$z', Kind::False_);
        self::assertType($state, '$s', Kind::True_);
    }

    public function testUnpackingFlatReferencesCreatesNoPhysicalRootSharing(): void
    {
        $state = self::analyse('$r = 1; $a = [5 => &$r]; $b = [...$a]; unset($r); $b[0] = false; $x = $a[5];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testUnpackingStringOverwriteDoesNotWriteFormerAlias(): void
    {
        $state = self::analyse('$r = 1; $s = 2; $a = [\'x\' => &$r]; $b = [\'x\' => &$s]; $c = [...$a, ...$b]; $c[\'x\'] = false; $d = [...$a, \'x\' => true]; $x = $r; $y = $d[\'x\'];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$s', Kind::False_);
        self::assertType($state, '$y', Kind::True_);
    }

    public function testUnpackingNestedReferencesPreservesPhysicalChildBacking(): void
    {
        $prefix = '$a = [[1, 2]]; $r =& $a[0][0]; $b = [...$a];';
        self::assertTrue(self::analyse($prefix . 'unset($r);')->isInvalidated());
        $state = self::analyse($prefix . '$b[0][1] = true; unset($r); $b[0][0] = false; $x = $a[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testUnpackingLoneReferenceCopiesByValue(): void
    {
        $state = self::analyse('$r = 1; $a = [&$r]; unset($r); $b = [...$a]; $b[0] = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
    }

    public function testUnpackingOrderUnknownAfterJoinDoesNotGuessNumericPositions(): void
    {
        $prefix = 'if ($flag) { $a = [5 => false, 2 => true]; } else { $a = [2 => true, 5 => false]; }';
        $state = self::analyse($prefix . '$x = $a[5];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertTrue(self::analyse($prefix . '$b = [...$a];')->isInvalidated());
    }

    public function testUnpackingRejectsUnsupportedSources(): void
    {
        foreach ([
            '$a = [...$missing];',
            '$a = [1]; $a = [...$a];',
            '$a = [1]; $r =& $a[0]; $b = $a; $c = [...$b];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testMixedLiteralCombinesReferenceCopyAndExplicitAlias(): void
    {
        $state = self::analyse('$r = 1; $a = [&$r, 2]; $b = [$a, &$r]; $b[0][1] = true; unset($r); $b[1] = false; $x = $a[0]; $y = $b[0][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::False_);
    }

    public function testMixedLiteralCombinesAllThreeForms(): void
    {
        $state = self::analyse('$r = 1; $s = 2; $a = [&$r, 3]; $b = [&$s, ...$a, $a]; $b[3][1] = true; $b[1] = false; $b[0] = true; $x = $a[0]; $y = $b[3][0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$y', Kind::False_);
        self::assertType($state, '$s', Kind::True_);
    }

    public function testMixedLiteralAllowsAlreadyLiveOffset(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = [&$a[0], ...$a]; $b[1] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertType($state, '$r', Kind::False_);
        self::assertFalse($state->arrays->hasSharedCopies());
    }

    public function testMixedLiteralRetainsExplicitSourceAfterSpreadOverwrite(): void
    {
        $state = self::analyse('$r = 1; $s = 2; $a = [\'x\' => &$r]; $b = [...$a, \'x\' => &$s]; $b[\'x\'] = false; $x = $r;');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertType($state, '$s', Kind::False_);
    }

    public function testMixedLiteralRejectsOrderDependentNewOffsetReferences(): void
    {
        foreach ([
            '$a = [1]; $b = [&$a[0], ...$a];',
            '$a = [1]; $b = [...$a, &$a[0]];',
            '$a = [1]; $b = [&$a[0], $a];',
            '$a = [1]; $r =& $a[0]; unset($r); $b = [&$a[0], ...$a];',
            '$r = 1; $a = [\'x\' => true]; $b = [\'x\' => &$r, ...$a];',
        ] as $source) {
            self::assertTrue(self::analyse($source)->isInvalidated(), $source);
        }
    }

    public function testMixedLiteralKeepsOrdinaryValueIndependent(): void
    {
        $state = self::analyse('$r = 1; $a = [2]; $b = [...$a, &$r, $r]; $b[1] = false; $x = $b[2];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$r', Kind::False_);
        self::assertType($state, '$x', Kind::Integer);
        self::assertTrue(self::analyse('$r = 1; $a = [2]; $b = [...$a, &$r];', false)->isInvalidated());
    }

    public function testShapeJoinPreservesRequiredReferenceAndOptionalSibling(): void
    {
        $state = self::analyse('$a = [1]; $r =& $a[0]; if ($flag) { $a[1] = true; } $r = false; $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);
        self::assertNull($state->arrays->valueOf('$a')?->read(1));
        self::assertNotNull($state->arrays->valueOf('$a')?->readIfPresent(1));
    }

    public function testOptionalShapeReferenceRequiresDefinitePresence(): void
    {
        $prefix = '$a = [1]; if ($flag) { $a[1] = true; }';
        self::assertTrue(self::analyse($prefix . '$r =& $a[1];')->isInvalidated());
        $state = self::analyse($prefix . '$a[1] = false; $r =& $a[1]; $r = true; $x = $a[1];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::True_);
    }

    public function testOptionalShapeUnsetRemovesPossibleKey(): void
    {
        $state = self::analyse('$a = [1]; if ($flag) { $a[1] = true; } unset($a[1]); $x = $a[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::Integer);
        self::assertNull($state->arrays->valueOf('$a')?->readIfPresent(1));
    }

    /** @param array<int, mixed> $values */
    private static function assertNativeFirstElement(array $values, bool $expected): void
    {
        self::assertSame($expected, $values[0]);
    }

    private static function assertType(HeapFlowState $state, string $name, Kind $kind): void
    {
        self::assertTrue($state->types->typeOf($name)->equivalent(AbstractType::of($kind)), $name);
    }

    private static function analyse(string $source, bool $references = true): HeapFlowState
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $graph = ControlFlowBuilder::build($parsed->ast);
        self::assertNotNull($graph);
        $domain = new PhpHeapTransfer(scopeId: 'array-element-reference-fixture', trackLocalReferences: $references);
        $states = DataFlowSolver::solve(graph: $graph, domain: $domain, initial: HeapFlowState::empty());
        self::assertNotNull($states);
        self::assertArrayHasKey($graph->exit, $states);

        return $states[$graph->exit];
    }
}
