<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SymbolTableTest extends TestCase
{
    #[Test]
    public function namesResolveFromTheInnermostScopeOutwardsIgnoringCase(): void
    {
        $table = new SymbolTable();
        $table->define('Shared', BindingKind::Class_, Span::zero());
        $table->define('onlyGlobal', BindingKind::Function_, Span::zero());

        self::assertSame('__global__', $table->currentScope());
        self::assertSame(1, $table->depth());

        $table->enterScope('App');
        $table->define('shared', BindingKind::Constant, Span::zero());

        self::assertSame('App', $table->currentScope());
        self::assertSame(2, $table->depth());
        self::assertSame(BindingKind::Constant, $table->resolve('SHARED'));
        self::assertSame(BindingKind::Function_, $table->resolve('OnlyGlobal'));
        self::assertTrue($table->hasInCurrentScope('Shared'));
        self::assertFalse($table->hasInCurrentScope('onlyGlobal'));
        self::assertFalse($table->has('missing'));
        self::assertNull($table->resolve('missing'));

        $table->enterScope('Inner');
        self::assertSame(3, $table->depth());
        self::assertSame(BindingKind::Constant, $table->resolve('shared'), 'an empty inner scope still sees the enclosing one');
        self::assertFalse($table->hasInCurrentScope('shared'));

        $table->exitScope();
        $table->exitScope();

        self::assertSame(BindingKind::Class_, $table->resolve('shared'));
        self::assertTrue($table->hasInCurrentScope('ONLYGLOBAL'));
    }

    #[Test]
    public function siblingScopesDoNotLeakBindings(): void
    {
        $table = new SymbolTable();
        $table->define('shared', BindingKind::Class_, Span::zero());
        $table->enterScope('first');
        $table->define('shared', BindingKind::Function_, Span::zero());
        $table->define('local', BindingKind::Parameter, Span::zero());
        $table->exitScope();
        $table->enterScope('second');

        self::assertFalse($table->has('local'));
        self::assertFalse($table->hasInCurrentScope('shared'));
        self::assertSame(BindingKind::Class_, $table->resolve('SHARED'));
        $table->define('shared', BindingKind::Trait_, Span::zero());
        self::assertSame(BindingKind::Trait_, $table->resolve('shared'));
        $table->exitScope();
        self::assertSame(BindingKind::Class_, $table->resolve('shared'));
        self::assertSame(1, $table->depth());
    }

    #[Test]
    public function anUnbalancedExitKeepsTheGlobalScope(): void
    {
        $table = new SymbolTable();
        $table->define('Kept', BindingKind::Class_, Span::zero());

        $table->exitScope();
        $table->exitScope();

        self::assertSame(1, $table->depth());
        self::assertSame('__global__', $table->currentScope());
        self::assertTrue($table->has('kept'));
    }

    #[Test]
    public function theBinderDefinesTopLevelDeclarationsAndImports(): void
    {
        $ast = (new PhpParser())->parse('<?php use Lib\Thing as Alias; use Lib\Other; class Box { function inside() {} } function helper() { function nested() {} }')->ast;
        self::assertNotNull($ast);

        $table = (new NameBinder())->bind($ast, new DiagnosticBag());

        self::assertSame(BindingKind::UseImport, $table->resolve('Alias'));
        self::assertSame(BindingKind::UseImport, $table->resolve('Other'));
        self::assertSame(BindingKind::Class_, $table->resolve('box'));
        self::assertSame(BindingKind::Function_, $table->resolve('helper'));
        self::assertNull($table->resolve('inside'), 'members bind in the class scope, which bind() leaves');
        self::assertNull($table->resolve('nested'));
        self::assertSame(1, $table->depth());
    }

    #[Test]
    public function unbracedNamespacesDoNotLeakIntoTheGlobalScope(): void
    {
        $result = (new PhpParser())->parse('<?php namespace First; use Vendor\\Thing as Alias; class A {} function f() {} namespace Second; interface B {} trait C {} enum D { case X; }');
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $table = (new NameBinder())->bind($result->ast, new DiagnosticBag());

        foreach (['Alias', 'A', 'f', 'B', 'C', 'D'] as $name) {
            self::assertFalse($table->has($name), $name);
        }

        self::assertSame(1, $table->depth());
        self::assertSame('__global__', $table->currentScope());
    }

    #[Test]
    public function classLikeDeclarationsHaveDistinctBindingKinds(): void
    {
        $result = (new PhpParser())->parse('<?php interface I {} trait T {} enum E { case A; } class C {} $value = new class {};');
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $table = (new NameBinder())->bind($result->ast, new DiagnosticBag());

        self::assertSame(BindingKind::Interface_, $table->resolve('i'));
        self::assertSame(BindingKind::Trait_, $table->resolve('t'));
        self::assertSame(BindingKind::Enum_, $table->resolve('e'));
        self::assertSame(BindingKind::Class_, $table->resolve('c'));
        self::assertFalse($table->has(''));
        self::assertSame(1, $table->depth());
    }

    #[Test]
    public function namespacedDeclarationsBindInTheNamespaceScope(): void
    {
        $ast = (new PhpParser())->parse('<?php namespace App { class Box {} } namespace { class Root {} }')->ast;
        self::assertNotNull($ast);

        $table = (new NameBinder())->bind($ast, new DiagnosticBag());

        self::assertNull($table->resolve('Box'));
        self::assertSame(BindingKind::Class_, $table->resolve('Root'));
    }
}
