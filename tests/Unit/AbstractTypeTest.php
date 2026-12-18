<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AbstractTypeTest extends TestCase
{
    #[Test]
    public function allCategoriesAreDisjointAndTogetherFormUnknown(): void
    {
        $union = AbstractType::bottom();

        foreach (Kind::cases() as $kind) {
            $atom = AbstractType::of($kind);
            self::assertTrue($atom->contains($kind));
            self::assertTrue($union->meet($atom)->isBottom());
            $union = $union->join($atom);
        }

        self::assertTrue($union->isUnknown());
        self::assertFalse($union->isBottom());
        self::assertTrue(AbstractType::of()->isBottom());
    }

    #[Test]
    public function classNamesAreCanonicalAndUnionsRetainAlternatives(): void
    {
        $a = AbstractType::exactObject('\App\Service');
        $b = AbstractType::exactObject('App\Other');
        self::assertSame('app\service', $a->exactClass());
        self::assertTrue($a->equivalent(AbstractType::exactObject('APP\SERVICE')));
        self::assertSame(['app\other', 'app\service'], $a->join($b)->exactClasses());
        self::assertNull($a->join($b)->exactClass());
        self::assertTrue($a->meet($b)->isBottom());
        self::assertTrue($a->join($b)->meet($a)->equivalent($a));

        $object = AbstractType::of(Kind::Object_);
        self::assertTrue($a->isSubtypeOf($object));
        self::assertFalse($object->isSubtypeOf($a));
        self::assertTrue($object->join($a)->equivalent($object));
        self::assertTrue($object->meet($a)->equivalent($a));
        self::assertNull($a->join(AbstractType::of(Kind::Null_))->exactClass());
    }

    #[Test]
    public function emptyExactClassRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AbstractType::exactObject('\\');
    }

    #[Test]
    public function latticeLawsForRepresentativeTypes(): void
    {
        $types = [
            AbstractType::bottom(),
            AbstractType::unknown(),
            AbstractType::of(Kind::Null_, Kind::Integer),
            AbstractType::of(Kind::False_, Kind::True_),
            AbstractType::of(Kind::Object_),
            AbstractType::exactObject('A'),
            AbstractType::exactObject('B'),
            AbstractType::exactObject('A')->join(AbstractType::exactObject('B')),
            AbstractType::exactObject('B')->join(AbstractType::of(Kind::Null_)),
        ];

        foreach ($types as $a) {
            self::assertTrue($a->join($a)->equivalent($a));
            self::assertTrue($a->meet($a)->equivalent($a));

            foreach ($types as $b) {
                self::assertTrue($a->join($b)->equivalent($b->join($a)));
                self::assertTrue($a->meet($b)->equivalent($b->meet($a)));
                self::assertTrue($a->join($a->meet($b))->equivalent($a));
                self::assertTrue($a->meet($a->join($b))->equivalent($a));
                self::assertTrue($a->isSubtypeOf($a->join($b)));
                self::assertTrue($a->meet($b)->isSubtypeOf($a));

                foreach ($types as $c) {
                    self::assertTrue($a->join($b)->join($c)->equivalent($a->join($b->join($c))));
                    self::assertTrue($a->meet($b)->meet($c)->equivalent($a->meet($b->meet($c))));
                }
            }
        }
    }

    #[Test]
    public function environmentAssignmentIsImmutableAndUnknownForgetsFacts(): void
    {
        $empty = TypeEnvironment::empty();
        $type = AbstractType::exactObject('A');
        $assigned = $empty->assign('$x', $type);

        self::assertTrue($empty->typeOf('$x')->isUnknown());
        self::assertSame('a', $assigned->typeOf('$x')->exactClass());
        self::assertTrue($assigned->typeOf('$X')->isUnknown());
        self::assertTrue($assigned->forget('$x')->equivalent($empty));
        self::assertFalse($assigned->equivalent($empty));
        self::assertTrue($assigned->assign('$x', AbstractType::unknown())->equivalent($empty));
    }

    #[Test]
    public function environmentJoinPreservesOnlyFactsKnownOnBothPaths(): void
    {
        $empty = TypeEnvironment::empty();
        $left = $empty->assign('$x', AbstractType::exactObject('A'))->assign('$y', AbstractType::of(Kind::Integer));
        $right = $empty->assign('$x', AbstractType::exactObject('B'))->assign('$z', AbstractType::of(Kind::String_));
        $joined = $left->join($right);

        self::assertSame(['a', 'b'], $joined->typeOf('$x')->exactClasses());
        self::assertTrue($joined->typeOf('$y')->isUnknown());
        self::assertTrue($joined->typeOf('$z')->isUnknown());
        self::assertTrue($joined->equivalent($right->join($left)));
        self::assertTrue($left->join($empty)->equivalent($empty));
        self::assertTrue($left->join($left)->equivalent($left));
    }

    #[Test]
    public function narrowingRejectsContradictionAndCanRefineUnknown(): void
    {
        $state = TypeEnvironment::empty();
        $a = AbstractType::exactObject('A');
        $nullable = $a->join(AbstractType::of(Kind::Null_));
        $refined = $state->assign('$x', $nullable)->narrow('$x', AbstractType::of(Kind::Object_));
        self::assertNotNull($refined);
        self::assertSame('a', $refined->typeOf('$x')->exactClass());
        self::assertNull($refined->narrow('$x', AbstractType::of(Kind::Null_)));
        $new = $state->narrow('$x', $a);
        self::assertNotNull($new);
        self::assertTrue($refined->equivalent($new));
    }

    #[Test]
    public function bottomCannotBeAssignedToReachableEnvironment(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TypeEnvironment::empty()->assign('$x', AbstractType::bottom());
    }

    #[Test]
    public function nonVariableKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TypeEnvironment::empty()->assign('123', AbstractType::of(Kind::Integer));
    }
}
