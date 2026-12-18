<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\ArrayKeyPresence;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ArraySnapshotResidualContractsTest extends TestCase
{
    #[Test]
    public function finiteCandidatesAcceptExactLimitAndRejectNext(): void
    {
        $integer = self::cell(Kind::Integer);
        $string = self::cell(Kind::String_);
        $base = self::filled(9);
        $keys = range(0, TypeEnvironment::MAX_KEY_CANDIDATES - 1);
        $nine = [...$keys, TypeEnvironment::MAX_KEY_CANDIDATES];
        $read = $base->readCandidates($keys);
        self::assertNotNull($read);
        self::assertTrue($read->equivalent($integer));
        self::assertNull($base->readCandidates($nine));
        $written = $base->writeCandidates($keys, $string);
        self::assertNotNull($written);
        foreach ($keys as $key) {
            self::assertSame(ArrayKeyPresence::Required, $written->presence($key));
            self::assertTrue($written->read($key)?->type->equivalent($integer->type->join($string->type)) === true);
        }

        self::assertTrue($written->read(8)?->equivalent($integer) === true);
        self::assertNull($base->writeCandidates($nine, $string));
        self::assertNull($base->readCandidates([0, 99]));
        self::assertNull($base->readCandidates([99, 0]));
    }

    #[Test]
    public function exactTreeBudgetCountsAllRepeatedChildValues(): void
    {
        $child = self::filled(127);
        $root = ArraySnapshot::empty();
        for ($i = 0; $i < 4; ++$i) {
            $root = $root->write($i, HeapCell::forArray($child));
            self::assertNotNull($root);
        }

        self::assertSame(512, $root->treeCells());
        self::assertSame(2, $root->depth());
        self::assertNotNull($root->writePath([0, 0], self::cell(Kind::String_)));
        self::assertNull($root->writePath([0, 127], self::cell(Kind::String_)));
        self::assertNull($root->write(4, self::cell(Kind::Integer)));
        $reduced = $root->withoutPath([0, 126]);
        self::assertNotNull($reduced);
        self::assertSame(511, $reduced->treeCells());
        $restored = $reduced->write(4, self::cell(Kind::Integer));
        self::assertNotNull($restored);
        self::assertSame(512, $restored->treeCells());
    }

    #[Test]
    public function absentFactsConsumeBudgetAndAreForgottenConservatively(): void
    {
        $open = ArraySnapshot::empty()->writeUnknown(self::cell(Kind::Integer), true);
        self::assertNotNull($open);
        $bounded = $open;
        for ($i = 0; $i < 128; ++$i) {
            $bounded = $bounded->withoutElement($i);
        }

        self::assertSame(129, $bounded->treeCells());
        self::assertSame(ArrayKeyPresence::Absent, $bounded->presence(127));
        self::assertSame(ArrayKeyPresence::Optional, $bounded->presence(128));
        self::assertNull($bounded->write(128, self::cell(Kind::Integer)));
        $replaced = $bounded->write(0, self::cell(Kind::String_));
        self::assertNotNull($replaced);
        self::assertSame(129, $replaced->treeCells());
        self::assertSame(ArrayKeyPresence::Required, $replaced->presence(0));

        $forgotten = $bounded->withoutElement(128);
        self::assertSame(1, $forgotten->treeCells());
        self::assertSame(ArrayKeyPresence::Optional, $forgotten->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $forgotten->presence(128));
        self::assertNull($forgotten->read(0));
        self::assertNotNull($forgotten->readIfPresent(0));
        self::assertSame(ArrayKeyPresence::Absent, $bounded->presence(0));
    }

    #[Test]
    public function integerOnlyWeakWriteDoesNotChangeStringTailOrAbsentStringFacts(): void
    {
        $int = self::cell(Kind::Integer);
        $str = self::cell(Kind::String_);
        $base = ArraySnapshot::empty()->writeUnknown($int, false);
        self::assertNotNull($base);
        $base = $base->withoutElement('01')->withoutElement(1);
        $updated = $base->writeUnknown($str, true);
        self::assertNotNull($updated);
        self::assertSame(ArrayKeyPresence::Absent, $updated->presence('01'));
        self::assertSame(ArrayKeyPresence::Optional, $updated->presence('1'));
        self::assertTrue($updated->additionalCell('01')?->equivalent($int) === true);
        self::assertTrue($updated->additionalCell('1')?->type->equivalent($int->type->join($str->type)) === true);
        self::assertSame(ArrayKeyPresence::Absent, $base->presence(1));
        self::assertNull($updated->orderedCells());
    }

    #[Test]
    public function nestedOpenShapesRejectReferenceRegistrationAndReferencedCellsCannotBeEmbedded(): void
    {
        $int = self::cell(Kind::Integer);
        $open = ArraySnapshot::empty()->writeUnknown($int, true);
        self::assertNotNull($open);
        $root = self::filled(1)->write('child', HeapCell::forArray($open));
        self::assertNotNull($root);
        self::assertFalse($root->isOpen());
        self::assertTrue($root->hasNestedValues());
        self::assertNull($root->withPathReference([0], '$r'));
        $referenced = self::filled(1)->withReferenceSlot(0, '$r');
        self::assertNull(ArraySnapshot::empty()->write('child', HeapCell::forArray($referenced)));
        self::assertNull($referenced->writeCandidates([0], $int));
    }

    #[Test]
    public function equivalentRequiresSameOptionalKeysNotJustSameCount(): void
    {
        $full = self::filled(2);
        $left = $full->join($full->withoutElement(0));
        $right = $full->join($full->withoutElement(1));
        self::assertNotNull($left);
        self::assertNotNull($right);
        self::assertSame(ArrayKeyPresence::Optional, $left->presence(0));
        self::assertSame(ArrayKeyPresence::Required, $left->presence(1));
        self::assertSame(ArrayKeyPresence::Required, $right->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $right->presence(1));
        self::assertFalse($left->equivalent($right));
        self::assertFalse($right->equivalent($left));
        $joined = $left->join($right);
        self::assertNotNull($joined);
        self::assertSame(ArrayKeyPresence::Optional, $joined->presence(0));
        self::assertSame(ArrayKeyPresence::Optional, $joined->presence(1));
        self::assertTrue($right->join($left)?->equivalent($joined) === true);
    }

    #[Test]
    public function numericPathReplacementRetiresOnlyCanonicalDescendants(): void
    {
        $child = self::filled(1);
        $root = ArraySnapshot::empty()->write(1, HeapCell::forArray($child));
        self::assertNotNull($root);
        $root = $root->write('01', HeapCell::forArray($child));
        self::assertNotNull($root);
        $root = $root->withPathReference([1, 0], '$r');
        self::assertNotNull($root);
        $root = $root->withPathReference(['01', 0], '$s');
        self::assertNotNull($root);
        $changed = $root->replacePath(['1'], self::cell(Kind::String_));
        self::assertNotNull($changed);
        self::assertSame(['$s' => ['01', 0]], $changed->referencePaths());
        self::assertTrue($changed->read(1)?->type->equivalent(AbstractType::of(Kind::String_)) === true);
        self::assertSame(['$r' => [1, 0], '$s' => ['01', 0]], $root->referencePaths());
        $removed = $root->withoutPath(['1', '0']);
        self::assertNotNull($removed);
        self::assertSame(['$s' => ['01', 0]], $removed->referencePaths());
        self::assertNull($removed->readPath([1, 0]));
        self::assertNotNull($removed->readPath(['01', 0]));
    }

    #[Test]
    public function referenceIdentityCannotSilentlyMoveToAnotherPath(): void
    {
        $base = self::filled(2);
        $first = $base->withPathReference([0], '$slot');
        self::assertNotNull($first);
        self::assertNull($first->withPathReference([1], '$slot'));
        $canonical = $first->withPathReference(['0'], '$slot');
        self::assertNotNull($canonical);
        self::assertTrue($canonical->equivalent($first));
        $second = $first->withPathReference([1], '$other');
        self::assertNotNull($second);
        self::assertSame(['$other' => [1], '$slot' => [0]], $second->referencePaths());
        self::assertSame(['$slot' => [0]], $first->referencePaths());
        self::assertFalse($base->hasReferences());
    }

    private static function filled(int $count): ArraySnapshot
    {
        $shape = ArraySnapshot::empty();
        $cell = self::cell(Kind::Integer);
        for ($i = 0; $i < $count; ++$i) {
            $shape = $shape->write($i, $cell);
            self::assertNotNull($shape);
        }

        return $shape;
    }

    private static function cell(Kind $kind): HeapCell
    {
        return new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
    }
}
