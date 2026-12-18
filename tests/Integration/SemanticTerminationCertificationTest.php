<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayItemNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NominalNameContext;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\PhpArrayValues;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SemanticTerminationCertificationTest extends TestCase
{
    #[Test]
    public function lineageRejectsCyclesAndUnknownOrNonClassParents(): void
    {
        $index = self::index('class A extends B {} class B extends A {} class C extends C {} class D extends Missing {} interface I {}');
        foreach (['A', 'B', 'C', 'D', 'I', 'Missing'] as $name) {
            self::assertNull($index->classLineage($name), $name);
        }
    }

    #[Test]
    public function lineageAcceptsExactDepthAndRejectsOneMore(): void
    {
        $source = 'class C0 {}';
        for ($i = 1; $i <= 64; ++$i) {
            $parent = $i - 1;
            $source .= " class C{$i} extends C{$parent} {}";
        }
        $index = self::index($source);
        $lineage = $index->classLineage('C63');
        self::assertNotNull($lineage);
        self::assertSame(array_map(static fn(int $i): string => 'c' . $i, range(63, 0)), array_keys($lineage));
        self::assertNull($index->classLineage('C64'));
    }

    #[Test]
    public function emptyAndNestedScopeLookupsTerminateAtTheGlobalFallback(): void
    {
        $table = new SymbolTable();
        self::assertNull($table->resolve('absent'));
        self::assertNull($table->resolveTyped('absent', BindingKind::Function_));
        $table->define('root', BindingKind::Function_, Span::zero());
        for ($i = 0; $i < 64; ++$i) {
            $table->enterScope('scope' . $i);
        }
        self::assertSame(BindingKind::Function_, $table->resolve('ROOT'));
        self::assertSame(BindingKind::Function_, $table->resolveTyped('ROOT', BindingKind::Function_));
        self::assertNull($table->resolveTyped('root', BindingKind::Constant));
        for ($i = 0; $i < 64; ++$i) {
            $table->exitScope();
        }
        self::assertSame(BindingKind::Function_, $table->resolveTyped('ROOT', BindingKind::Function_));
    }

    #[Test]
    public function qualifiedAliasesAndImplicitArrayKeysRemainUnambiguous(): void
    {
        $names = new NominalNameContext('Local', ['alias' => 'vendor\\entity']);
        self::assertSame('vendor\\entity', $names->resolve('ALIAS'));
        self::assertSame('vendor\\entity\\child', $names->resolve('Alias\\Child'));
        self::assertSame('local\\child', $names->resolve('Child'));
        $span = Span::zero();
        $value = new LiteralNode(TokenKind::LiteralInteger, '7', $span);
        $implicit = new ArrayItemNode(null, $value, false, $span);
        $explicit = new ArrayItemNode($value, $value, false, $span);
        $arrays = new PhpArrayValues();
        self::assertSame(2, $arrays->literalKey($implicit, 2, false));
        self::assertNull($arrays->literalKey($implicit, 2, true));
        self::assertSame(7, $arrays->literalKey($explicit, 2, false));
    }

    private static function index(string $source): NominalTypeIndex
    {
        $result = (new PhpParser())->parse('<?php ' . $source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $index = NominalTypeIndex::fromBlock($result->ast);
        self::assertNotNull($index);

        return $index;
    }
}
