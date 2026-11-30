<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AbstractType;
use KaririCode\Parser\Semantic\ControlFlowBuilder;
use KaririCode\Parser\Semantic\DataFlowSolver;
use KaririCode\Parser\Semantic\HeapFlowState;
use KaririCode\Parser\Semantic\PhpHeapTransfer;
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
        $r =& $a[0];
        $b = $a;
        $b[0] = false;
        unset($r);
        $a[0] = true;
        self::assertTrue($b[0]);
    }

    public function testDirectOrdinaryOffsetWriteAlsoSeparates(): void
    {
        $state = self::analyse('$a = [1, 2]; $r =& $a[0]; $b = $a; $b[1] = true; unset($r); $a[0] = false; $x = $b[0];');
        self::assertFalse($state->isInvalidated());
        self::assertType($state, '$x', Kind::False_);

        $a = [1, 2];
        $r =& $a[0];
        $b = $a;
        $b[1] = true;
        unset($r);
        $a[0] = false;
        self::assertFalse($b[0]);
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
