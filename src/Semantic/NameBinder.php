<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Contract\BudgetAwareBinder;
use KaririCode\Parser\Contract\SymbolResolver;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\Symbol\BuiltinRegistry;

/**
 * Pass 3: walks the tree and defines its classes, functions and use
 * imports in a SymbolTable, with a scope per namespace, class and function;
 * isKnownSymbol() tells a host whether a name is a PHP built-in or known to
 * its SymbolResolver.
 *
 * Preconditions: the tree comes from PhpParser.
 *
 * Thread-safety: keeps no state between calls; each bind() builds a new
 * table.
 *
 * Side effects: none. The binder reports no undefined names, because
 * without the host's class map that would be false positives.
 *
 * Example:
 *
 *     $known = (new NameBinder($resolver))->isKnownSymbol('Psr\Log\LoggerInterface');
 *
 * References: ADR-004 (built-ins first, then the resolver); SPEC-001 §4.3.
 * ARFA 1.3 P4: the class map stays behind the SymbolResolver contract.
 */
final class NameBinder implements BudgetAwareBinder
{
    public function __construct(
        private readonly ?SymbolResolver $externalResolver = null,
        private readonly BuiltinRegistry $builtins = new BuiltinRegistry(),
    ) {}

    #[\Override]
    public function bind(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget = null): SymbolTable
    {
        $table = new SymbolTable();
        $this->visit(node: $ast, table: $table, budget: $budget);

        return $table;
    }

    private function visit(Node $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $budget?->checkpoint($node->span());

        if ($node instanceof Decl\NamespaceNode) {
            $this->visitNamespace(node: $node, table: $table, budget: $budget);

            return;
        }

        if ($node instanceof Decl\ClassNode || $node instanceof Decl\FunctionNode) {
            $this->visitDeclaration(node: $node, table: $table, budget: $budget);

            return;
        }

        if ($node instanceof Decl\UseNode) {
            $table->define(name: $node->alias() ?? $this->extractShortName($node->name()), kind: BindingKind::UseImport, span: $node->span());

            return;
        }

        $this->visitAll(nodes: $node instanceof BlockNode ? $node->statements() : $node->children(), table: $table, budget: $budget);
    }

    private function visitNamespace(Decl\NamespaceNode $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $name = $node->name();

        if ($name !== null) {
            $table->enterScope($name);
        }

        $this->visitAll(nodes: $node->statements(), table: $table, budget: $budget);

        if ($name !== null) {
            $table->exitScope();
        }
    }

    /** A class binds its members' scope, a function its body's; parameters stay unbound. */
    private function visitDeclaration(Decl\ClassNode|Decl\FunctionNode $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $table->define(name: $node->name(), kind: $node instanceof Decl\ClassNode ? BindingKind::Class_ : BindingKind::Function_, span: $node->span());
        $table->enterScope($node->name());

        if ($node instanceof Decl\ClassNode) {
            $this->visitAll(nodes: $node->members(), table: $table, budget: $budget);
        } else {
            $body = $node->body();
            $this->visitAll(nodes: $body === null ? [] : [$body], table: $table, budget: $budget);
        }

        $table->exitScope();
    }

    /** @param list<Node> $nodes */
    private function visitAll(array $nodes, SymbolTable $table, ?ResourceBudget $budget): void
    {
        foreach ($nodes as $node) {
            $this->visit(node: $node, table: $table, budget: $budget);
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
     * host's class map that would produce false positives (9700 reserved).
     */
    public function isKnownSymbol(string $name): bool
    {
        if ($this->builtins->has($name)) {
            return true;
        }

        return $this->externalResolver?->resolve($name) !== null;
    }
}
