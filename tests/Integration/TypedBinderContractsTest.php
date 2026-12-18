<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Contract\SymbolResolver;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TypedBinderContractsTest extends TestCase
{
    #[Test]
    public function binderRecordsConstantsWithoutReplacingClassOrFunctionBindings(): void
    {
        $source = '<?php class Shared {} function Shared() {} const Shared = 1, shared = 2;';
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $table = (new NameBinder())->bind($result->ast, new DiagnosticBag());
        self::assertSame(BindingKind::Class_, $table->resolveTyped('SHARED', BindingKind::Class_));
        self::assertSame(BindingKind::Function_, $table->resolveTyped('SHARED', BindingKind::Function_));
        self::assertSame(BindingKind::Constant, $table->resolveTyped('Shared', BindingKind::Constant));
        self::assertSame(BindingKind::Constant, $table->resolveTyped('shared', BindingKind::Constant));
        self::assertNull($table->resolveTyped('SHARED', BindingKind::Constant));
        self::assertSame(BindingKind::Function_, $table->resolve('SHARED'));
    }

    #[Test]
    public function namespaceConstantBindingsDoNotLeak(): void
    {
        $result = (new PhpParser())->parse('<?php namespace App { const VALUE = 1; } namespace { const ROOT = 2; }', new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $table = (new NameBinder())->bind($result->ast, new DiagnosticBag());
        self::assertNull($table->resolveTyped('VALUE', BindingKind::Constant));
        self::assertSame(BindingKind::Constant, $table->resolveTyped('ROOT', BindingKind::Constant));
        self::assertNull($table->resolve('ROOT'));
        self::assertSame(1, $table->depth());
    }

    #[Test]
    public function portableAndRuntimeSymbolNamespacesAreIndependent(): void
    {
        $registry = new BuiltinRegistry();
        self::assertTrue($registry->hasOfKind('\STRLEN', SymbolKind::Function_, false));
        self::assertFalse($registry->hasOfKind('strlen', SymbolKind::Constant, false));
        self::assertFalse($registry->hasOfKind('strlen', SymbolKind::Class_, false));
        self::assertTrue($registry->hasOfKind('Countable', SymbolKind::Interface_, false));
        self::assertFalse($registry->hasOfKind('Countable', SymbolKind::Function_, false));
        self::assertTrue($registry->hasOfKind('\PHP_EOL', SymbolKind::Constant, false));
        self::assertFalse($registry->hasOfKind('php_eol', SymbolKind::Constant));
        self::assertFalse($registry->hasOfKind('PHP_EOL', SymbolKind::Function_));
        self::assertTrue($registry->hasOfKind('TrUe', SymbolKind::Constant, false));
        self::assertFalse($registry->hasOfKind('T_STRING', SymbolKind::Constant, false));
        self::assertTrue($registry->hasOfKind('T_STRING', SymbolKind::Constant));
        self::assertFalse($registry->hasOfKind('assert', SymbolKind::Function_, false));
        self::assertTrue($registry->hasOfKind('assert', SymbolKind::Function_));
    }

    #[Test]
    public function binderRejectsWrongHostCategoryAndPreservesFallbackSpelling(): void
    {
        $resolver = new class implements SymbolResolver {
            /** @var list<string> */
            public array $seen = [];

            public function resolve(string $name): ?SymbolKind
            {
                $this->seen[] = $name;

                return match ($name) {
                    'Vendor\Task' => SymbolKind::Interface_,
                    'Vendor\RUN' => SymbolKind::Function_,
                    'Vendor\FLAG' => SymbolKind::Constant,
                    default => null,
                };
            }
        };
        $binder = new NameBinder($resolver);
        self::assertTrue($binder->isKnownSymbolOfKind('STRLEN', SymbolKind::Function_));
        self::assertSame([], $resolver->seen);
        self::assertTrue($binder->isKnownSymbolOfKind('Vendor\Task', SymbolKind::Class_));
        self::assertFalse($binder->isKnownSymbolOfKind('Vendor\Task', SymbolKind::Function_));
        self::assertTrue($binder->isKnownSymbolOfKind('Vendor\RUN', SymbolKind::Function_));
        self::assertFalse($binder->isKnownSymbolOfKind('Vendor\RUN', SymbolKind::Constant));
        self::assertTrue($binder->isKnownSymbolOfKind('Vendor\FLAG', SymbolKind::Constant));
        self::assertFalse($binder->isKnownSymbolOfKind('Vendor\flag', SymbolKind::Constant));
        self::assertSame(['Vendor\Task', 'Vendor\Task', 'Vendor\RUN', 'Vendor\RUN', 'Vendor\FLAG', 'Vendor\flag'], $resolver->seen);
    }
}
