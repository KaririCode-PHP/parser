<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Visitor;

use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\TraversalLifecycle;

/**
 * Resolves the names a tree uses to fully qualified names under the current
 * namespace and its class imports, and records each resolution in the
 * `resolvedName` attribute of the NameNode. Function and constant names are
 * resolved like class names: PHP's fallback to the global function or
 * constant is decided at run time and is not modelled.
 *
 * Preconditions: runs under NodeTraverser, which visits declarations in
 * source order.
 *
 * Thread-safety: keeps the namespace and imports of the traversal in
 * progress; one traversal at a time.
 *
 * Side effects: none beyond its own state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\NameResolver;
 * use KaririCode\Parser\Core\Visitor\NodeTraverser;
 *
 * $ast = (new PhpParser())->parse('<?php use Billing\Money; new Money();')->ast;
 * assert($ast !== null);
 *
 * $resolved = (new NodeTraverser())->addVisitor(new NameResolver())->traverse($ast);
 * $name = $resolved->children()[1]->children()[0]->children()[0];
 *
 * assert($name->attribute('resolvedName') === 'Billing\Money');
 * ```
 *
 * References: nikic/php-parser NameResolver, the model. ARFA 1.3 P1:
 * annotations on copies, never on the input tree.
 *
 * @api
 */
final class NameResolver implements TraversalLifecycle
{
    private string $namespace = '';

    /** @var array<string, string> alias → FQCN */
    private array $useMap = [];

    /** @var list<array{string, array<string, string>}> */
    private array $contexts = [];

    #[\Override]
    public function beginTraversal(): void
    {
        $this->namespace = '';
        $this->useMap = [];
        $this->contexts = [];
    }

    #[\Override]
    public function endTraversal(): void
    {
        $this->beginTraversal();
    }

    #[\Override]
    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof NamespaceNode) {
            if ($node->attribute('bracedNamespace') === true || $node->statements() !== []) {
                $this->contexts[] = [$this->namespace, $this->useMap];
            }
            $this->namespace = $node->name() ?? '';
            $this->useMap = [];

            return null;
        }

        // Function and constant imports live in their own symbol tables.
        if ($node instanceof UseNode && !\in_array(needle: $node->type(), haystack: ['function', 'const'], strict: true)) {
            $alias = $node->alias() ?? $this->extractShortName($node->name());
            $this->useMap[strtolower($alias)] = ltrim($node->name(), '\\');

            return null;
        }

        if ($node instanceof NameNode) {
            $resolved = $this->resolveNode($node);

            if ($resolved !== $node->name()) {
                return $node->withAttribute('resolvedName', $resolved);
            }
        }

        return null;
    }

    #[\Override]
    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof NamespaceNode && ($node->attribute('bracedNamespace') === true || $node->statements() !== []) && $this->contexts !== []) {
            [$this->namespace, $this->useMap] = array_pop($this->contexts);
        }

        return null;
    }

    private function resolveNode(NameNode $node): string
    {
        return $node->attribute('intrinsicGlobal') === true ? strtolower($node->name()) : $this->resolve($node->name());
    }

    public function resolve(string $name): string
    {
        // Special class names and constants are never namespaced
        if (\in_array(needle: strtolower($name), haystack: ['self', 'parent', 'static', 'true', 'false', 'null'], strict: true)) {
            return $name;
        }

        // Already fully qualified
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        // Relative names bypass imports.
        if (str_starts_with(strtolower($name), 'namespace\\')) {
            return ltrim($this->namespace . '\\' . substr($name, 10), '\\');
        }

        // Check use map
        $parts = explode('\\', $name);
        $first = strtolower($parts[0]);

        if (isset($this->useMap[$first])) {
            $parts[0] = $this->useMap[$first];

            return implode('\\', $parts);
        }

        // Prepend current namespace
        if ($this->namespace !== '') {
            return $this->namespace . '\\' . $name;
        }

        return $name;
    }

    public function namespace_(): string
    {
        return $this->namespace;
    }

    /** @return array<string, string> */
    public function useMap(): array
    {
        return $this->useMap;
    }

    private function extractShortName(string $fqn): string
    {
        $parts = explode('\\', $fqn);

        return $parts[\count($parts) - 1];
    }
}
