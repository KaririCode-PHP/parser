<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DeclaredPropertyResolver at the edges the escaped mutants of wave 5
 * marked: which global blocks it takes, which accesses and receivers it
 * resolves, and the classes a lineage may hold (bounded size and depth,
 * no trait, no magic accessor, no promoted parameter), from a global
 * block and from a nominal index.
 */
final class MutationDeclaredPropertyEdgesTest extends TestCase
{
    #[Test]
    public function aGlobalBlockOfNamedClassesDeclaredOnce(): void
    {
        self::assertNotNull(self::fromBlock('class A {}'));
        // A function is no class; a name declared twice is not resolved.
        self::assertNull(self::fromBlock('class A {} function f() {}'));
        self::assertNull(self::fromBlock('class A {} class A {}'));
    }

    #[Test]
    public function aGlobalBlockHoldsUpTo256Classes(): void
    {
        $classes = '';

        for ($i = 0; $i < 256; ++$i) {
            $classes .= "class C{$i} {} ";
        }

        self::assertNotNull(self::fromBlock($classes));
        self::assertNull(self::fromBlock($classes . 'class C256 {}'));
    }

    #[Test]
    public function onlyAPlainAccessOnAnExactClassIsResolved(): void
    {
        $resolver = self::fromBlock('class A { public $p; }');
        self::assertNotNull($resolver);

        self::assertSame('a', $resolver->resolve(self::access('$a->p'), AbstractType::exactObject('A'))?->owner);
        self::assertNull($resolver->resolve(self::access('$a->p'), AbstractType::of(Kind::Object_)));
        self::assertNull($resolver->resolve(self::access('$a?->p'), AbstractType::exactObject('A')));
        self::assertNull($resolver->resolve(self::access('$a->$p'), AbstractType::exactObject('A')));
    }

    #[Test]
    public function aParentNamedFullyQualifiedIsFollowed(): void
    {
        $resolver = self::fromBlock('class B { public $p; } class A extends \B {}');
        self::assertNotNull($resolver);

        self::assertSame('b', $resolver->resolve(self::access('$a->p'), AbstractType::exactObject('A'))?->owner);
    }

    #[Test]
    public function aLineageOfUpTo64Classes(): void
    {
        $classes = 'class C0 { public $p; }';

        for ($i = 1; $i <= 64; ++$i) {
            $classes .= ' class C' . $i . ' extends C' . ($i - 1) . ' {}';
        }

        $resolver = self::fromBlock($classes);
        self::assertNotNull($resolver);

        self::assertSame('c0', $resolver->resolve(self::access('$a->p'), AbstractType::exactObject('C63'))?->owner);
        self::assertNull($resolver->resolve(self::access('$a->p'), AbstractType::exactObject('C64')));
    }

    #[Test]
    public function aCyclicLineageIsNotResolved(): void
    {
        $resolver = self::fromBlock('class A extends B { public $p; } class B extends A {}');
        self::assertNotNull($resolver);

        self::assertNull($resolver->resolve(self::access('$a->p'), AbstractType::exactObject('A')));
    }

    #[Test]
    public function aClassOfUpTo256Members(): void
    {
        $members = '';

        for ($i = 0; $i < 256; ++$i) {
            $members .= "public \$p{$i}; ";
        }

        foreach ([[$members, 'a'], [$members . 'public $p256;', null]] as [$body, $owner]) {
            $resolver = self::fromBlock("class A { {$body} }");
            self::assertNotNull($resolver);
            self::assertSame($owner, $resolver->resolve(self::access('$a->p0'), AbstractType::exactObject('A'))?->owner);
        }
    }

    /**
     * A trait, a magic accessor in any case or a promoted parameter may add
     * or intercept properties the declarations do not show.
     */
    #[Test]
    public function classesWhosePropertiesTheDeclarationsMayNotShow(): void
    {
        foreach ([
            'trait'              => 'class A { use T; public $p; }',
            'magic getter'       => 'class A { public $p; public function __GET($name) {} }',
            'promoted parameter' => 'class A { public $p; public function __construct(public int $q) {} }',
        ] as $case => $source) {
            $access = self::access('$a->p');
            $type   = AbstractType::exactObject('A');
            $block  = self::fromBlock($source);
            self::assertNotNull($block, $case);
            self::assertNull($block->resolve($access, $type), $case);

            $index = NominalTypeIndex::fromBlock(self::block($source));
            self::assertNotNull($index, $case);
            self::assertNull(DeclaredPropertyResolver::fromIndex($index)->resolve($access, $type), $case);
        }
    }

    private static function fromBlock(string $source): ?DeclaredPropertyResolver
    {
        return DeclaredPropertyResolver::fromGlobalBlock(self::block($source));
    }

    private static function block(string $source): BlockNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);

        return $parsed->ast;
    }

    private static function access(string $source): PropertyAccessNode
    {
        $statement = self::block('$x = ' . $source . ';')->statements()[0];
        $assign    = $statement->children()[0];
        self::assertInstanceOf(AssignNode::class, $assign);
        $access = $assign->value();
        self::assertInstanceOf(PropertyAccessNode::class, $access);

        return $access;
    }
}
