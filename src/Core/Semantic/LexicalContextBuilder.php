<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Enum\NodeKind;

/**
 * Source-ordered, bounded lexical annotations for one PHP source unit.
 *
 * Preconditions: compiler-valid source; only unconditional named declarations
 * are indexed, each under its namespace, braced or not. Unsupported nested
 * scopes receive no annotations.
 * Thread-safety: isolated mutable builder per source unit.
 * Side effects: local index construction only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalContextBuilder;
 *
 * $ast = (new PhpParser())->parse('<?php namespace App; function total() {}')->ast;
 * assert($ast instanceof BlockNode);
 *
 * $index = (new LexicalContextBuilder())->build($ast);
 *
 * assert($index !== null && array_keys($index->callables) === ['app\total']);
 * ```
 *
 * References: PHP namespace sections and lexical scope.
 *
 * @experimental
 */
final class LexicalContextBuilder
{
    private const int MAX_NODES = 8192;
    private const int MAX_DEPTH = 64;
    private const int MAX_DECLARATIONS = 256;

    /** @var array<int, LexicalSite> */
    private array $sites = [];
    /** @var array<string, CallGraphCallable> */
    private array $callables = [];
    /** @var array<string, NominalDeclaration> */
    private array $nominals = [];

    public function build(BlockNode $block): ?LexicalContextIndex
    {
        $names = new LexicalNameContext();

        if (!$this->record($block, new LexicalScope($names)) || !$this->section($block->statements(), $names)) {
            return null;
        }

        return new LexicalContextIndex(sites: $this->sites, callables: $this->callables, nominals: $this->nominals);
    }

    /** @param list<Node> $statements */
    private function section(array $statements, LexicalNameContext $names): bool
    {
        foreach ($statements as $node) {
            $next = $this->entry($node, $names);

            if ($next === null) {
                return false;
            }

            $names = $next;
        }

        return true;
    }

    private function entry(Node $node, LexicalNameContext $names): ?LexicalNameContext
    {
        if ($node instanceof NamespaceNode) {
            return $this->namespaceSection($node, $names);
        }

        if ($node instanceof UseNode || $node instanceof UseGroupNode) {
            return $this->imports($node, $names);
        }

        return $this->declaration($node, $names) ? $names : null;
    }

    /**
     * The names in force after $node: those of the namespace itself after
     * `namespace App;`, whose content follows it in the tree up to the next
     * namespace; the outer ones after a braced namespace.
     */
    private function namespaceSection(NamespaceNode $node, LexicalNameContext $outer): ?LexicalNameContext
    {
        $names = new LexicalNameContext($node->name() ?? '');

        if (!$this->record($node, new LexicalScope($names)) || !$this->section($node->statements(), $names)) {
            return null;
        }

        return $node->statements() === [] && $node->attribute('bracedNamespace') !== true ? $names : $outer;
    }

    private function imports(UseNode|UseGroupNode $node, LexicalNameContext $names): ?LexicalNameContext
    {
        if (!$this->tree(node: $node, scope: new LexicalScope($names), depth: 0)) {
            return null;
        }

        foreach ($node instanceof UseNode ? [$node] : $node->uses() as $use) {
            $names = $names->withImport($use);

            if ($names === null) {
                return null;
            }
        }

        return $names;
    }

    private function declaration(Node $node, LexicalNameContext $names): bool
    {
        if ($node instanceof ClassNode || $node instanceof InterfaceNode) {
            return $this->nominal($node, $names);
        }

        if ($node instanceof FunctionNode) {
            $key = $names->nominal()->declaredName($node->name());
            $scope = new LexicalScope(names: $names, callable: $key);

            return $this->callable($node, $scope);
        }

        return self::unsupportedScope($node) || $this->tree(node: $node, scope: new LexicalScope($names), depth: 0);
    }

    private function nominal(ClassNode|InterfaceNode $node, LexicalNameContext $names): bool
    {
        $name = $names->nominal()->declaredName($node->name());

        if ($node->name() === '' || isset($this->nominals[$name]) || count($this->nominals) >= self::MAX_DECLARATIONS) {
            return false;
        }

        $this->nominals[$name] = new NominalDeclaration(name: $name, node: $node, context: $names->nominal());
        $called = $node instanceof ClassNode && $node->isFinal() ? $name : null;
        $scope = new LexicalScope(names: $names, class: $name, calledClass: $called);

        return $this->classTree($node, $scope);
    }

    private function classTree(ClassNode|InterfaceNode $node, LexicalScope $scope): bool
    {
        if (!$this->record($node, $scope)) {
            return false;
        }

        foreach ($node->children() as $child) {
            $ok = $child instanceof MethodNode ? $this->method($child, $scope)
                : $this->tree(node: $child, scope: $scope, depth: 1);

            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    private function method(MethodNode $node, LexicalScope $scope): bool
    {
        if ($scope->class === null) {
            return false;
        }

        $key = $scope->class . '::' . strtolower($node->name());
        $method = new LexicalScope(names: $scope->names, class: $scope->class, callable: $key, calledClass: $scope->calledClass);

        return $this->callable($node, $method);
    }

    private function callable(FunctionNode|MethodNode $node, LexicalScope $scope): bool
    {
        $key = $scope->callable;

        if ($key === null || isset($this->callables[$key]) || count($this->callables) >= self::MAX_DECLARATIONS) {
            return false;
        }

        if ($node->body() !== null) {
            $this->callables[$key] = new CallGraphCallable(key: $key, node: $node, context: $scope->dispatch(), lexical: $scope->names);
        }

        return $this->tree(node: $node, scope: $scope, depth: 0);
    }

    private function tree(Node $node, LexicalScope $scope, int $depth): bool
    {
        if ($depth >= self::MAX_DEPTH || !$this->record($node, $scope)) {
            return false;
        }

        foreach ($node->children() as $child) {
            if (self::unsupportedScope($child)) {
                continue;
            }

            if (!$this->tree(node: $child, scope: $scope, depth: $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private function record(Node $node, LexicalScope $scope): bool
    {
        if (count($this->sites) >= self::MAX_NODES || isset($this->sites[spl_object_id($node)])) {
            return false;
        }

        $this->sites[spl_object_id($node)] = new LexicalSite($node, $scope);

        return true;
    }

    /**
     * Scopes whose nodes get no site. A method comes through method() and
     * a namespace through entry(): neither sits inside a statement.
     */
    private static function unsupportedScope(Node $node): bool
    {
        return match ($node->kind()) {
            NodeKind::Closure, NodeKind::ArrowFunction, NodeKind::Function_,
            NodeKind::Class_, NodeKind::Interface_, NodeKind::Trait_, NodeKind::Enum_ => true,
            default => false,
        };
    }
}
