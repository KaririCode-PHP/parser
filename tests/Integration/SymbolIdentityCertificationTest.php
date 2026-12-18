<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SymbolIdentityCertificationTest extends TestCase
{
    #[Test]
    public function legacyNestedNamesAreCaseInsensitive(): void
    {
        $table = new SymbolTable();
        $table->define('Example', BindingKind::Class_, Span::zero());
        $table->enterScope('nested');
        $table->define('EXAMPLE', BindingKind::Function_, Span::zero());
        self::assertSame(BindingKind::Function_, $table->resolve('example'));
        $table->exitScope();
        self::assertSame(BindingKind::Class_, $table->resolve('example'));
    }

    #[Test]
    public function typedCategoriesKeepDistinctNamesAndSeparateBindings(): void
    {
        foreach ([BindingKind::Function_, BindingKind::Namespace_, BindingKind::UseImport] as $kind) {
            $table = new SymbolTable();
            $table->defineTyped('First', $kind);
            self::assertSame($kind, $table->resolveTyped('FIRST', $kind));
            self::assertNull($table->resolveTyped('Second', $kind));
            self::assertFalse($table->hasTypedInCurrentScope('Second', $kind));
            $table->enterScope('nested');
            self::assertSame($kind, $table->resolveTyped('first', $kind));
            self::assertFalse($table->hasTypedInCurrentScope('first', $kind));
            $table->defineTyped('Second', $kind);
            self::assertTrue($table->hasTypedInCurrentScope('SECOND', $kind));
            self::assertFalse($table->hasTypedInCurrentScope('FIRST', $kind));
        }
    }

    #[Test]
    public function constantsNormalizeOnlyNamespaceAndPreserveBoundaries(): void
    {
        $table = new SymbolTable();
        $table->defineTyped('Alpha\\Exact', BindingKind::Constant);
        self::assertSame(BindingKind::Constant, $table->resolveTyped('ALPHA\\Exact', BindingKind::Constant));
        self::assertNull($table->resolveTyped('Alpha\\exact', BindingKind::Constant));
        self::assertNull($table->resolveTyped('Blpha\\Exact', BindingKind::Constant));
        $table->defineTyped('A\\bc', BindingKind::Constant);
        self::assertNull($table->resolveTyped('Ca\\b', BindingKind::Constant));
    }
}
