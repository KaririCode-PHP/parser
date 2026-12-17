<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
use PHPUnit\Framework\TestCase;

final class LocalAliasRelationsTest extends TestCase
{
    public function testIndependentSlotsAreNotAliases(): void
    {
        $state = LocalAliasRelations::empty();
        self::assertTrue($state->mustAlias('$a', '$a'));
        self::assertTrue($state->mayAlias('$a', '$a'));
        self::assertFalse($state->mustAlias('$a', '$b'));
        self::assertFalse($state->mayAlias('$a', '$b'));
        self::assertSame(['$a'], $state->affectedByWrite('$a'));
        self::assertSame(['$a'], $state->definiteWriteTargets('$a'));
    }

    public function testReferenceBindingCreatesSymmetricTransitiveMustGroup(): void
    {
        $empty = LocalAliasRelations::empty();
        $state = $empty->bind('$a', '$b')->bind('$c', '$a');
        self::assertFalse($empty->mayAlias('$a', '$b'));
        self::assertTrue($state->mustAlias('$b', '$a'));
        self::assertTrue($state->mustAlias('$b', '$c'));
        self::assertTrue($state->mayAlias('$c', '$b'));
        self::assertSame(['$a', '$b', '$c'], $state->definiteWriteTargets('$a'));
        self::assertSame(['$a', '$b', '$c'], $state->affectedByWrite('$b'));
        self::assertSame($state, $state->bind('$a', '$a'));
    }

    public function testRebindingDetachesOnlyTheTarget(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b')->bind('$c', '$a');
        $rebound = $state->bind('$a', '$d');
        self::assertFalse($rebound->mayAlias('$a', '$b'));
        self::assertFalse($rebound->mustAlias('$a', '$c'));
        self::assertTrue($rebound->mustAlias('$b', '$c'));
        self::assertTrue($rebound->mustAlias('$a', '$d'));
        self::assertSame(['$a', '$d'], $rebound->affectedByWrite('$d'));
    }

    public function testDetachPreservesRemainingAliases(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b')->bind('$c', '$b');
        $detached = $state->detach('$b');
        self::assertTrue($detached->mustAlias('$a', '$c'));
        self::assertFalse($detached->mayAlias('$a', '$b'));
        self::assertSame(['$b'], $detached->affectedByWrite('$b'));
        self::assertTrue($state->mustAlias('$a', '$b'));
    }

    public function testJoinUsesIntersectionForMustAndUnionForMay(): void
    {
        $empty = LocalAliasRelations::empty();
        $left = $empty->bind('$a', '$b');
        $right = $empty->bind('$b', '$c');
        $join = $left->join($right);
        self::assertFalse($join->mustAlias('$a', '$b'));
        self::assertTrue($join->mayAlias('$a', '$b'));
        self::assertTrue($join->mayAlias('$b', '$c'));
        self::assertFalse($join->mayAlias('$a', '$c'));
        self::assertSame(['$a', '$b', '$c'], $join->affectedByWrite('$b'));
        self::assertSame(['$b'], $join->definiteWriteTargets('$b'));
    }

    public function testRebindPropagatesPossibleAliasesWithoutInventingMustAliases(): void
    {
        $empty = LocalAliasRelations::empty();
        $joined = $empty->join($empty->bind('$a', '$b'));
        $state = $joined->bind('$c', '$a');
        self::assertTrue($state->mustAlias('$a', '$c'));
        self::assertTrue($state->mayAlias('$b', '$c'));
        self::assertFalse($state->mustAlias('$b', '$c'));
    }

    public function testJoinIsCommutativeAssociativeAndIdempotent(): void
    {
        $empty = LocalAliasRelations::empty();
        $a = $empty->bind('$a', '$b');
        $b = $empty->bind('$b', '$c');
        $c = $a->bind('$d', '$a');
        self::assertTrue($a->join($b)->equivalent($b->join($a)));
        self::assertTrue($a->join($b)->join($c)->equivalent($a->join($b->join($c))));
        self::assertTrue($a->join($a)->equivalent($a));
        self::assertFalse($a->equivalent($a->join($empty)));
        self::assertTrue($a->equivalent($empty->bind('$b', '$a')));
    }

    public function testVariableNamesAreCaseSensitive(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b');
        self::assertFalse($state->mayAlias('$A', '$b'));
    }

    public function testDynamicNamesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LocalAliasRelations::empty()->bind('$$a', '$b');
    }
}
