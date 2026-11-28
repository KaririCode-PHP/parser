<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Contract\Binder;
use KaririCode\Parser\Contract\SymbolResolver;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Semantic\Symbol\BuiltinRegistry;

// ── Name Binder ──────────────────────────────────────────────────────
//
// Pass 3 (Bind): resolves names to declarations, populates the
// symbol table, and emits diagnostics 9200–9221 (SPEC-001 §4.3).
// ADR-004: queries BuiltinRegistry first, then SymbolResolver.

final class NameBinder implements Binder
{
    public function __construct(
        private readonly ?SymbolResolver $externalResolver = null,
    ) {}

    public function bind(Node $ast, DiagnosticBag $bag): SymbolTable
    {
        BuiltinRegistry::register();

        $table = new SymbolTable();
        $this->visit($ast, $table, $bag);

        return $table;
    }

    private function visit(Node $node, SymbolTable $table, DiagnosticBag $bag): void
    {
        if ($node instanceof Decl\NamespaceNode) {
            if ($node->name() !== null) {
                $table->enterScope($node->name());
            }

            foreach ($node->statements() as $child) {
                $this->visit($child, $table, $bag);
            }

            if ($node->name() !== null) {
                $table->exitScope();
            }

            return;
        }

        if ($node instanceof Decl\ClassNode) {
            $table->define($node->name(), BindingKind::Class_, $node->span());
            $table->enterScope($node->name());

            foreach ($node->members() as $member) {
                $this->visit($member, $table, $bag);
            }

            $table->exitScope();

            return;
        }

        if ($node instanceof Decl\FunctionNode) {
            $table->define($node->name(), BindingKind::Function_, $node->span());
            $table->enterScope($node->name());

            if ($node->body() !== null) {
                $this->visit($node->body(), $table, $bag);
            }

            $table->exitScope();

            return;
        }

        if ($node instanceof Decl\UseNode) {
            $alias = $node->alias() ?? $this->extractShortName($node->name());
            $table->define($alias, BindingKind::UseImport, $node->span());

            return;
        }

        if ($node instanceof BlockNode) {
            foreach ($node->statements() as $child) {
                $this->visit($child, $table, $bag);
            }

            return;
        }

        foreach ($node->children() as $child) {
            $this->visit($child, $table, $bag);
        }
    }

    private function extractShortName(string $fqn): string
    {
        $parts = explode('\\', $fqn);

        return $parts[\count($parts) - 1];
    }

    /**
     * True when $name is a PHP built-in (ADR-004 registry) or is known to
     * the external resolver supplied by the host (IDE index, autoloader).
     * The binder itself never reports undefined symbols: without the
     * host's class map that would produce false positives (9200 reserved).
     */
    public function isKnownSymbol(string $name): bool
    {
        if (BuiltinRegistry::has($name)) {
            return true;
        }

        return $this->externalResolver?->resolve($name) !== null;
    }
}
