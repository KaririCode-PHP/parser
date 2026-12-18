<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Semantic\LocalAliasRelations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LocalAliasRelationsTest extends TestCase
{
    #[Test]
    public function independentSlotsAreNotAliases(): void
    {
        $state = LocalAliasRelations::empty();
        self::assertTrue($state->mustAlias('$a', '$a'));
        self::assertTrue($state->mayAlias('$a', '$a'));
        self::assertFalse($state->mustAlias('$a', '$b'));
        self::assertFalse($state->mayAlias('$a', '$b'));
        self::assertSame(['$a'], $state->affectedByWrite('$a'));
        self::assertSame(['$a'], $state->definiteWriteTargets('$a'));
    }

    #[Test]
    public function referenceBindingCreatesSymmetricTransitiveMustGroup(): void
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

    #[Test]
    public function rebindingDetachesOnlyTheTarget(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b')->bind('$c', '$a');
        $rebound = $state->bind('$a', '$d');
        self::assertFalse($rebound->mayAlias('$a', '$b'));
        self::assertFalse($rebound->mustAlias('$a', '$c'));
        self::assertTrue($rebound->mustAlias('$b', '$c'));
        self::assertTrue($rebound->mustAlias('$a', '$d'));
        self::assertSame(['$a', '$d'], $rebound->affectedByWrite('$d'));
    }

    #[Test]
    public function detachPreservesRemainingAliases(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b')->bind('$c', '$b');
        $detached = $state->detach('$b');
        self::assertTrue($detached->mustAlias('$a', '$c'));
        self::assertFalse($detached->mayAlias('$a', '$b'));
        self::assertSame(['$b'], $detached->affectedByWrite('$b'));
        self::assertTrue($state->mustAlias('$a', '$b'));
    }

    #[Test]
    public function joinUsesIntersectionForMustAndUnionForMay(): void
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

    #[Test]
    public function rebindPropagatesPossibleAliasesWithoutInventingMustAliases(): void
    {
        $empty = LocalAliasRelations::empty();
        $joined = $empty->join($empty->bind('$a', '$b'));
        $state = $joined->bind('$c', '$a');
        self::assertTrue($state->mustAlias('$a', '$c'));
        self::assertTrue($state->mayAlias('$b', '$c'));
        self::assertFalse($state->mustAlias('$b', '$c'));
    }

    #[Test]
    public function joinIsCommutativeAssociativeAndIdempotent(): void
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

    #[Test]
    public function variableNamesAreCaseSensitive(): void
    {
        $state = LocalAliasRelations::empty()->bind('$a', '$b');
        self::assertFalse($state->mayAlias('$A', '$b'));
    }

    #[Test]
    public function dynamicNamesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LocalAliasRelations::empty()->bind('$$a', '$b');
    }
}
