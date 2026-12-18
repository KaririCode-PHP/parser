<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\NominalTypeResolver;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NominalResolverBoundaryContractsTest extends TestCase
{
    #[Test]
    public function relativeNamesRequireCertifiedLateStaticClass(): void
    {
        $index = self::index();
        $owner = $index->declaration('Base');
        self::assertNotNull($owner);
        $resolver = new NominalTypeResolver($index, $owner, 'Child');
        self::assertSame('base', $resolver->resolveName('SELF'));
        self::assertNull($resolver->resolveName('parent'));
        self::assertSame('child', $resolver->resolveName('STATIC'));
        self::assertNull((new NominalTypeResolver($index, $owner, 'Other'))->resolveName('static'));
        self::assertNull((new NominalTypeResolver($index, $owner, 'Missing'))->resolveName('static'));
        self::assertNull((new NominalTypeResolver($index, $owner))->resolveName('static'));
        $child = $index->declaration('Child');
        self::assertNotNull($child);
        self::assertSame('base', (new NominalTypeResolver($index, $child))->resolveName('parent'));
    }

    #[Test]
    public function allExactReceiverAlternativesMustSatisfyNominalType(): void
    {
        $resolver = self::resolver();
        $child = AbstractType::exactObject('Child');
        $base = AbstractType::exactObject('Base');
        $other = AbstractType::exactObject('Other');
        $target = self::type('Base');
        self::assertTrue($resolver->accepts($target, $child->join($base)));
        self::assertFalse($resolver->accepts($target, $child->join($other)));
        self::assertFalse($resolver->accepts($target, AbstractType::of(Kind::Object_)));
        self::assertFalse($resolver->accepts($target, AbstractType::exactObject('Missing')));
        self::assertFalse($resolver->accepts($target, $child->join(AbstractType::of(Kind::Integer))));
    }

    #[Test]
    public function dnfRequiresEveryIntersectionMemberOrAnotherUnionArm(): void
    {
        $resolver = self::resolver();
        $intersection = new TypeNode('', false, false, true, [self::type('Base'), self::type('Marker')], Span::zero());
        $union = new TypeNode('', false, true, false, [$intersection, self::type('null')], Span::zero());
        self::assertTrue($resolver->accepts($union, AbstractType::exactObject('Child')));
        self::assertFalse($resolver->accepts($union, AbstractType::exactObject('Base')));
        self::assertTrue($resolver->accepts($union, AbstractType::of(Kind::Null_)));
        self::assertTrue($resolver->accepts($union, AbstractType::exactObject('Child')->join(AbstractType::of(Kind::Null_))));
        self::assertFalse($resolver->accepts($union, AbstractType::of(Kind::Integer)));
    }

    #[Test]
    public function scalarTypesDoNotAssumeCoercionOrCallableProof(): void
    {
        $resolver = self::resolver();
        self::assertTrue($resolver->accepts(self::type('BOOL'), AbstractType::of(Kind::True_, Kind::False_)));
        self::assertFalse($resolver->accepts(self::type('true'), AbstractType::of(Kind::True_, Kind::False_)));
        self::assertFalse($resolver->accepts(self::type('false'), AbstractType::of(Kind::True_)));
        self::assertFalse($resolver->accepts(self::type('float'), AbstractType::of(Kind::Integer)));
        self::assertTrue($resolver->accepts(self::type('iterable'), AbstractType::of(Kind::Array_)));
        self::assertFalse($resolver->accepts(self::type('iterable'), AbstractType::of(Kind::Object_)));
        foreach (['void', 'never', 'callable'] as $name) {
            self::assertFalse($resolver->accepts(self::type($name), AbstractType::of(Kind::String_)));
        }
        self::assertTrue($resolver->accepts(self::type('mixed'), AbstractType::unknown()));
        self::assertFalse($resolver->accepts(self::type('mixed'), AbstractType::bottom()));
        self::assertTrue($resolver->accepts(new TypeNode('int', true, false, false, [], Span::zero()), AbstractType::of(Kind::Integer, Kind::Null_)));
    }

    #[Test]
    public function compoundTypeBudgetsRejectOversizedOrEmptyTypes(): void
    {
        $resolver = self::resolver();
        $value = AbstractType::of(Kind::Integer);
        $atom = self::type('int');
        $wide = new TypeNode('', false, true, false, array_fill(0, 32, $atom), Span::zero());
        $oversized = new TypeNode('', false, true, false, array_fill(0, 33, $atom), Span::zero());
        self::assertTrue($resolver->accepts($wide, $value));
        self::assertFalse($resolver->accepts($oversized, $value));
        self::assertFalse($resolver->accepts(new TypeNode('', false, false, true, [], Span::zero()), $value));
        $nested = $atom;
        for ($i = 0; $i < 8; ++$i) {
            $nested = new TypeNode('', false, true, false, [$nested], Span::zero());
        }

        self::assertTrue($resolver->accepts($nested, $value));
        self::assertFalse($resolver->accepts(new TypeNode('', false, true, false, [$nested], Span::zero()), $value));
    }

    #[Test]
    public function fullTypeShapeBudgetCannotBeBypassedBySuccessfulUnionArm(): void
    {
        $resolver = self::resolver();
        $value = AbstractType::of(Kind::Integer);
        $atom = self::type('int');
        $wide = new TypeNode('', false, true, false, array_fill(0, 32, $atom), Span::zero());
        // 1 root + 31 groups of 33 visits = 1024.
        $atLimit = new TypeNode('', false, true, false, array_fill(0, 31, $wide), Span::zero());
        self::assertTrue($resolver->accepts($atLimit, $value));
        $overLimit = new TypeNode('', false, true, false, [$atom, ...array_fill(0, 31, $wide)], Span::zero());
        self::assertFalse($resolver->accepts($overLimit, $value));

        $oversized = new TypeNode('', false, true, false, array_fill(0, 33, $atom), Span::zero());
        $invalid = new TypeNode('', false, true, false, [$atom, $oversized], Span::zero());
        self::assertFalse($resolver->accepts($invalid, $value));
    }

    #[Test]
    public function subtypeTraversalPreservesThreeValuedResults(): void
    {
        $index = self::index();
        self::assertTrue($index->isSubtype('CHILD', '\\BASE'));
        self::assertTrue($index->isSubtype('Child', 'MARKER'));
        self::assertTrue($index->isSubtype('Base', 'Base'));
        self::assertFalse($index->isSubtype('Other', 'Base'));
        self::assertFalse($index->isSubtype('Base', 'Child'));
        self::assertNull($index->isSubtype('Child', 'Missing'));
        self::assertNull($index->isSubtype('Missing', 'Base'));
        self::assertNull($index->isSubtype('Missing', 'Missing'));
    }

    #[Test]
    public function unresolvedParentDoesNotInvalidateIndependentPositiveProof(): void
    {
        $result = (new PhpParser())->parse('<?php interface Marker {} class Other {} class Child extends Missing implements Marker {}', new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $index = NominalTypeIndex::fromBlock($result->ast);
        self::assertNotNull($index);
        self::assertTrue($index->isSubtype('Child', 'Marker'));
        self::assertNull($index->isSubtype('Child', 'Other'));
        self::assertFalse($index->isSubtype('Other', 'Marker'));
    }

    private static function type(string $name): TypeNode
    {
        return new TypeNode($name, false, false, false, [], Span::zero());
    }

    private static function resolver(): NominalTypeResolver
    {
        $index = self::index();
        $owner = $index->declaration('Base');
        self::assertNotNull($owner);

        return new NominalTypeResolver($index, $owner);
    }

    private static function index(): NominalTypeIndex
    {
        $result = (new PhpParser())->parse('<?php interface Marker {} class Base {} class Child extends Base implements Marker {} class Other {}', new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $index = NominalTypeIndex::fromBlock($result->ast);
        self::assertNotNull($index);

        return $index;
    }
}
