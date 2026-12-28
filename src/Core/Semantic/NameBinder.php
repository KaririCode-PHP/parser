<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Contract\BudgetAwareBinder;
use KaririCode\Parser\Contract\SymbolResolver;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\BindingKind;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;

/**
 * Records the names that a file declares and imports, for the checks that need
 * them. Pass 3: walks the tree and defines its classes, functions and use
 * imports in a SymbolTable, with a scope per namespace, class-like and function;
 * isKnownSymbol() tells a host whether a name is a PHP built-in or known to
 * its SymbolResolver. Given `new BuiltinRegistry($config->targetVersion)`,
 * the built-ins php-src added or removed after PHP 8.4 follow the target,
 * not the PHP that runs the analysis.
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
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Enum\BindingKind;
 *
 * $ast = (new PhpParser())->parse('<?php function total(): int { return 0; }')->ast;
 * assert($ast !== null);
 * $binder = new NameBinder();
 *
 * $symbols = $binder->bind($ast, new DiagnosticBag());
 *
 * assert($symbols->resolve('total') === BindingKind::Function_);
 * assert($binder->isKnownSymbol('strlen') && !$binder->isKnownSymbol('total'));
 * ```
 *
 * References: ADR-004 (built-ins first, then the resolver); SPEC-001 §4.3.
 * ARFA 1.3 P4: the class map stays behind the SymbolResolver contract.
 *
 * @api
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
        if ($ast instanceof BlockNode) {
            $budget?->checkpoint($ast->span());
            $this->visitFile(nodes: $ast->statements(), table: $table, budget: $budget);
        } else {
            $this->visit(node: $ast, table: $table, budget: $budget);
        }

        return $table;
    }

    /** @param list<Node> $nodes */
    private function visitFile(array $nodes, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $activeNamespace = false;

        foreach ($nodes as $node) {
            if ($node instanceof Decl\NamespaceNode) {
                if ($activeNamespace) {
                    $table->exitScope();
                }

                $activeNamespace = self::isNamespaceMarker($node);
                if ($activeNamespace) {
                    $budget?->checkpoint($node->span());
                    $table->enterScope($node->name() ?? '');

                    continue;
                }
            }

            $this->visit(node: $node, table: $table, budget: $budget);
        }

        if ($activeNamespace) {
            $table->exitScope();
        }
    }

    private static function isNamespaceMarker(Decl\NamespaceNode $node): bool
    {
        return $node->name() !== null && $node->attribute('bracedNamespace') !== true && $node->statements() === [];
    }

    private function visit(Node $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $budget?->checkpoint($node->span());

        if ($node instanceof Decl\NamespaceNode) {
            $this->visitNamespace(node: $node, table: $table, budget: $budget);

            return;
        }

        if ($node instanceof Decl\FunctionNode) {
            $this->visitDeclaration(node: $node, table: $table, budget: $budget);

            return;
        }

        if ($node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\TraitNode || $node instanceof Decl\EnumNode) {
            $this->visitClassLike(node: $node, table: $table, budget: $budget);

            return;
        }

        $this->visitOther(node: $node, table: $table, budget: $budget);
    }

    private function visitOther(Node $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        if ($node instanceof ConstNode) {
            foreach ($node->constants() as $name => $value) {
                $table->defineTyped(name: $name, kind: BindingKind::Constant);
                $this->visit(node: $value, table: $table, budget: $budget);
            }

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

    private function visitDeclaration(Decl\FunctionNode $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $table->define(name: $node->name(), kind: BindingKind::Function_, span: $node->span());
        $table->enterScope($node->name());
        $body = $node->body();
        $this->visitAll(nodes: $body === null ? [] : [$body], table: $table, budget: $budget);
        $table->exitScope();
    }

    private function visitClassLike(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node, SymbolTable $table, ?ResourceBudget $budget): void
    {
        $kind = match (true) {
            $node instanceof Decl\InterfaceNode => BindingKind::Interface_,
            $node instanceof Decl\TraitNode => BindingKind::Trait_,
            $node instanceof Decl\EnumNode => BindingKind::Enum_,
            default => BindingKind::Class_,
        };

        if ($node->name() !== '') {
            $table->define(name: $node->name(), kind: $kind, span: $node->span());
        }

        $table->enterScope($node->name());
        $this->visitAll(nodes: $node->members(), table: $table, budget: $budget);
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

    /**
     * Category-aware host lookup. Class-like kinds share a namespace.
     * The legacy untyped lookup remains available for existing consumers.
     */
    public function isKnownSymbolOfKind(string $name, SymbolKind $kind): bool
    {
        if ($this->builtins->hasOfKind($name, $kind)) {
            return true;
        }

        $resolved = $this->externalResolver?->resolve($name);
        if ($resolved === null) {
            return false;
        }

        return match ($kind) {
            SymbolKind::Function_, SymbolKind::Constant => $resolved === $kind,
            SymbolKind::Class_, SymbolKind::Interface_, SymbolKind::Trait_, SymbolKind::Enum_ => in_array(
                needle: $resolved,
                haystack: [SymbolKind::Class_, SymbolKind::Interface_, SymbolKind::Trait_, SymbolKind::Enum_],
                strict: true,
            ),
        };
    }
}
