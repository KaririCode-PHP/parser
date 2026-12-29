<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\NominalTypeResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NominalTypeResolutionTest extends TestCase
{
    private const string DECLARATIONS = 'namespace Model { interface I {} interface J extends I {} class Base implements J {} class Child extends Base {} class Other {} } namespace App { use Model\{Base as ParentType, I, J}; class Holder extends ParentType { public (I&J)|null $item; public ParentType|int $union; public self $own; public parent $parent; } }';

    #[Test]
    public function namespaceImportsAndTransitiveInterfaceSubtyping(): void
    {
        $index = self::index(self::DECLARATIONS);
        self::assertTrue($index->isSubtype('MODEL\Child', 'model\i'));
        self::assertTrue($index->isSubtype('app\holder', 'Model\Base'));
        self::assertFalse($index->isSubtype('model\other', 'model\i'));
        self::assertFalse($index->isSubtype('model\base', 'model\child'));
        $holder = $index->declaration('App\Holder');
        self::assertNotNull($holder);
        self::assertSame('model\base', $holder->context->resolve('ParentType'));
        self::assertSame('model\base\detail', $holder->context->resolve('ParentType\Detail'));
        self::assertSame('app\local', $holder->context->resolve('namespace\Local'));
        self::assertSame('model\i', $holder->context->resolve('\Model\I'));
    }

    #[Test]
    public function unknownAncestorsDoNotEstablishNegativeSubtyping(): void
    {
        $index = self::index('class A extends Missing {} class B {}');
        self::assertNull($index->isSubtype('A', 'B'));
        self::assertNull($index->isSubtype('Missing', 'B'));
        self::assertNull($index->isSubtype('A', 'Missing'));
    }

    #[Test]
    public function aSemicolonNamespaceOwnsTheDeclarationsUpToTheNextOne(): void
    {
        $index = self::index('namespace App; use Model\Base; class A extends Base {} namespace Model; class Base {} class A extends Base {}');

        self::assertSame(['app\a', 'model\base', 'model\a'], array_keys($index->declarations()));
        self::assertNotNull($index->declaration('App\A'));
        self::assertNull($index->declaration('A'));
        self::assertTrue($index->isSubtype('App\A', 'Model\Base'));
        self::assertFalse($index->isSubtype('App\A', 'Model\A'));
    }

    #[Test]
    public function aDeclareWithoutBodyDoesNotHideTheDeclarations(): void
    {
        $index = self::index('declare(strict_types=1); namespace A; class B {} declare(ticks=1); class C extends B {}');

        self::assertSame(['a\b', 'a\c'], array_keys($index->declarations()));
        self::assertTrue($index->isSubtype('A\C', 'A\B'));
    }

    #[Test]
    public function aDeclareWithABodyGivesNoIndex(): void
    {
        foreach (['declare(ticks=1) { class A {} }', 'declare(ticks=1) {}'] as $source) {
            $parsed = (new PhpParser())->parse('<?php ' . $source);
            self::assertInstanceOf(BlockNode::class, $parsed->ast);
            self::assertNull(NominalTypeIndex::fromBlock($parsed->ast), $source);
        }
    }

    #[Test]
    public function cycleAndDuplicateDeclarationsAreConservative(): void
    {
        $index = self::index('class A extends B {} class B extends A {} class C {}');
        self::assertNull($index->isSubtype('A', 'C'));
        self::assertNull($index->classLineage('A'));
        $parsed = (new PhpParser())->parse('<?php class A {} class a {}');
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        self::assertNull(NominalTypeIndex::fromBlock($parsed->ast));
    }

    #[Test]
    public function dnfAcceptsAllPossibleRuntimeValuesNotJustOne(): void
    {
        $index = self::index(self::DECLARATIONS);
        $owner = $index->declaration('app\holder');
        self::assertNotNull($owner);
        $resolver = new NominalTypeResolver($index, $owner);
        $type = self::propertyType($index, 'item');
        $value = AbstractType::exactObject('model\child')->join(AbstractType::of(Kind::Null_));
        self::assertTrue($resolver->accepts($type, $value));
        self::assertFalse($resolver->accepts($type, $value->join(AbstractType::exactObject('model\other'))));
        self::assertFalse($resolver->accepts($type, AbstractType::of(Kind::Object_)));
    }

    #[Test]
    public function unionDistributesAcrossScalarAndNominalAlternatives(): void
    {
        $index = self::index(self::DECLARATIONS);
        $owner = $index->declaration('app\holder');
        self::assertNotNull($owner);
        $resolver = new NominalTypeResolver($index, $owner);
        $type = self::propertyType($index, 'union');
        $value = AbstractType::exactObject('model\child')->join(AbstractType::of(Kind::Integer));
        self::assertTrue($resolver->accepts($type, $value));
        self::assertFalse($resolver->accepts($type, $value->join(AbstractType::of(Kind::String_))));
    }

    #[Test]
    public function relativeNamesRequireCorrectLexicalAndLateStaticContext(): void
    {
        $index = self::index(self::DECLARATIONS);
        $owner = $index->declaration('app\holder');
        self::assertNotNull($owner);
        $resolver = new NominalTypeResolver($index, $owner);
        self::assertSame('app\holder', $resolver->resolveName('self'));
        self::assertSame('model\base', $resolver->resolveName('parent'));
        self::assertNull($resolver->resolveName('static'));
        $late = new NominalTypeResolver(index: $index, owner: $owner, lateStatic: 'App\Holder');
        self::assertSame('app\holder', $late->resolveName('static'));
        $wrong = new NominalTypeResolver(index: $index, owner: $owner, lateStatic: 'Model\Other');
        self::assertNull($wrong->resolveName('static'));
        self::assertTrue($resolver->accepts(self::propertyType($index, 'parent'), AbstractType::exactObject('model\child')));
    }

    #[Test]
    public function declaredPropertyResolutionUsesNominalConstraint(): void
    {
        $index = self::index(self::DECLARATIONS);
        $parsed = (new PhpParser())->parse('<?php $a->item;');
        self::assertFalse($parsed->hasErrors());
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $expression = $parsed->ast->statements()[0]->children()[0];
        self::assertInstanceOf(PropertyAccessNode::class, $expression);
        $property = DeclaredPropertyResolver::fromIndex($index)->resolve($expression, AbstractType::exactObject('App\Holder'));
        self::assertNotNull($property);
        self::assertSame('app\holder', $property->owner);
        self::assertTrue($property->allowsWrite(AbstractType::exactObject('model\child')));
        self::assertFalse($property->allowsWrite(AbstractType::exactObject('model\other')));
        self::assertFalse($property->allowsReference());
    }

    private static function index(string $source): NominalTypeIndex
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);

        return $index;
    }

    private static function propertyType(NominalTypeIndex $index, string $name): TypeNode
    {
        $owner = $index->declaration('app\holder');
        self::assertNotNull($owner);

        foreach ($owner->node->members() as $member) {
            if ($member instanceof PropertyNode && $member->name() === $name) {
                $type = $member->type();
                self::assertInstanceOf(TypeNode::class, $type);

                return $type;
            }
        }

        self::fail('Property not found');
    }
}
