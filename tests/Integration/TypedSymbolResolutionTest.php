<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TypedSymbolResolutionTest extends TestCase
{
    #[Test]
    public function distinctSymbolCategoriesAndExactSpellingCoexist(): void
    {
        $table = new SymbolTable();
        $span = Span::zero();
        $table->define('Value', BindingKind::Class_, $span);
        $table->define('Value', BindingKind::Function_, $span);
        $table->define('Value', BindingKind::Constant, $span);
        $table->define('$Value', BindingKind::Variable, $span);
        $table->define('$value', BindingKind::Parameter, $span);
        $table->define('Value', BindingKind::Label, $span);
        $table->define('Value', BindingKind::UseImport, $span);
        $table->define('Value', BindingKind::Namespace_, $span);
        self::assertSame(BindingKind::Class_, $table->resolveTyped('VALUE', BindingKind::Interface_));
        self::assertSame(BindingKind::Function_, $table->resolveTyped('VALUE', BindingKind::Function_));
        self::assertSame(BindingKind::Constant, $table->resolveTyped('Value', BindingKind::Constant));
        self::assertNull($table->resolveTyped('VALUE', BindingKind::Constant));
        self::assertSame(BindingKind::Variable, $table->resolveTyped('$Value', BindingKind::Parameter));
        self::assertSame(BindingKind::Parameter, $table->resolveTyped('$value', BindingKind::Variable));
        self::assertNull($table->resolveTyped('$VALUE', BindingKind::Variable));
        self::assertSame(BindingKind::Label, $table->resolveTyped('Value', BindingKind::Label));
        self::assertNull($table->resolveTyped('value', BindingKind::Label));
        self::assertSame(BindingKind::UseImport, $table->resolveTyped('VALUE', BindingKind::UseImport));
        self::assertSame(BindingKind::Namespace_, $table->resolveTyped('VALUE', BindingKind::Namespace_));
        self::assertSame(BindingKind::Namespace_, $table->resolve('VALUE'));
    }

    #[Test]
    public function typedLookupOnlyShadowsMatchingCategoryAndPreservesScopes(): void
    {
        $table = new SymbolTable();
        $span = Span::zero();
        $table->define('Shared', BindingKind::Class_, $span);
        $table->define('Shared', BindingKind::Function_, $span);
        $table->enterScope('inner');
        $table->define('SHARED', BindingKind::Trait_, $span);
        self::assertSame(BindingKind::Trait_, $table->resolveTyped('shared', BindingKind::Class_));
        self::assertSame(BindingKind::Function_, $table->resolveTyped('SHARED', BindingKind::Function_));
        self::assertTrue($table->hasTypedInCurrentScope('shared', BindingKind::Enum_));
        self::assertFalse($table->hasTypedInCurrentScope('shared', BindingKind::Function_));
        $table->exitScope();
        self::assertSame(BindingKind::Class_, $table->resolveTyped('shared', BindingKind::Trait_));
        self::assertTrue($table->hasTypedInCurrentScope('shared', BindingKind::Function_));
        self::assertNull($table->resolveTyped('missing', BindingKind::Class_));
    }

    #[Test]
    public function typedOnlyDefinitionPreservesNestedScopeStack(): void
    {
        $table = new SymbolTable();
        $table->defineTyped('ROOT', BindingKind::Constant);
        $table->enterScope('outer');
        $table->defineTyped('LOCAL', BindingKind::Constant);
        $table->enterScope('inner');
        $table->defineTyped('INNER', BindingKind::Constant);
        self::assertSame(3, $table->depth());
        self::assertSame('inner', $table->currentScope());
        self::assertSame(BindingKind::Constant, $table->resolveTyped('ROOT', BindingKind::Constant));
        self::assertSame(BindingKind::Constant, $table->resolveTyped('LOCAL', BindingKind::Constant));
        self::assertTrue($table->hasTypedInCurrentScope('INNER', BindingKind::Constant));
        self::assertNull($table->resolve('INNER'));
        $table->exitScope();
        self::assertSame('outer', $table->currentScope());
        self::assertNull($table->resolveTyped('INNER', BindingKind::Constant));
        self::assertTrue($table->hasTypedInCurrentScope('LOCAL', BindingKind::Constant));
        $table->exitScope();
        self::assertSame(1, $table->depth());
        self::assertNull($table->resolveTyped('LOCAL', BindingKind::Constant));
        self::assertTrue($table->hasTypedInCurrentScope('ROOT', BindingKind::Constant));
    }

    #[Test]
    public function qualifiedConstantNormalizesNamespaceButNotFinalIdentifier(): void
    {
        $table = new SymbolTable();
        $table->define('App\Sub\VALUE', BindingKind::Constant, Span::zero());
        self::assertSame(BindingKind::Constant, $table->resolveTyped('APP\sub\VALUE', BindingKind::Constant));
        self::assertNull($table->resolveTyped('App\Sub\value', BindingKind::Constant));
        self::assertNull($table->resolveTyped('App\VALUE', BindingKind::Constant));
    }

    #[Test]
    public function strictBuiltinLookupPreservesOrdinaryConstantCase(): void
    {
        $registry = new BuiltinRegistry();
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kindStrict('\PHP_EOL'));
        self::assertNull(BuiltinRegistry::kindStrict('php_eol'));
        self::assertFalse($registry->hasStrict('Php_Eol', includeRuntime: false));
        self::assertFalse($registry->hasStrict('php_eol'));
        self::assertTrue($registry->hasStrict('PHP_EOL'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kindStrict('TrUe'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kindStrict('FaLsE'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kindStrict('NuLl'));
        self::assertSame(SymbolKind::Function_, BuiltinRegistry::kindStrict('\STRLEN'));
        self::assertSame(SymbolKind::Class_, BuiltinRegistry::kindStrict('\StdClass'));
        self::assertTrue($registry->hasStrict('T_STRING'));
        self::assertFalse($registry->hasStrict('t_string'));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kind('php_eol'));
    }
}
