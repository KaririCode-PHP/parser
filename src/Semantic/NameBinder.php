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

    #[\Override]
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
            $this->visitNamespace($node, $table, $bag);

            return;
        }

        if ($node instanceof Decl\ClassNode || $node instanceof Decl\FunctionNode) {
            $this->visitDeclaration($node, $table, $bag);

            return;
        }

        if ($node instanceof Decl\UseNode) {
            $table->define($node->alias() ?? $this->extractShortName($node->name()), BindingKind::UseImport, $node->span());

            return;
        }

        $this->visitAll($node instanceof BlockNode ? $node->statements() : $node->children(), $table, $bag);
    }

    private function visitNamespace(Decl\NamespaceNode $node, SymbolTable $table, DiagnosticBag $bag): void
    {
        $name = $node->name();

        if ($name !== null) {
            $table->enterScope($name);
        }

        $this->visitAll($node->statements(), $table, $bag);

        if ($name !== null) {
            $table->exitScope();
        }
    }

    /** A class binds its members' scope, a function its body's; parameters stay unbound. */
    private function visitDeclaration(Decl\ClassNode|Decl\FunctionNode $node, SymbolTable $table, DiagnosticBag $bag): void
    {
        $table->define($node->name(), $node instanceof Decl\ClassNode ? BindingKind::Class_ : BindingKind::Function_, $node->span());
        $table->enterScope($node->name());

        if ($node instanceof Decl\ClassNode) {
            $this->visitAll($node->members(), $table, $bag);
        } else {
            $body = $node->body();
            $this->visitAll($body === null ? [] : [$body], $table, $bag);
        }

        $table->exitScope();
    }

    /** @param list<Node> $nodes */
    private function visitAll(array $nodes, SymbolTable $table, DiagnosticBag $bag): void
    {
        foreach ($nodes as $node) {
            $this->visit($node, $table, $bag);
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
