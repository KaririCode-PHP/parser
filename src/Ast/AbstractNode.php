<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast;

use KaririCode\Parser\Contract\Node;
use KaririCode\Parser\Contract\Position;
use KaririCode\Parser\Contract\Visitor;
use WeakReference;

/**
 * Abstract base class for all AST nodes providing common functionality.
 *
 * AbstractNode implements the Node interface and provides:
 * - Position tracking for all nodes
 * - Parent-child relationships
 * - Attribute storage (comments, metadata)
 * - Visitor pattern support
 * - Immutable update methods (withAttributes)
 * - Serialization support
 *
 * Design Principles:
 * - Immutability: Nodes are immutable by default (withX methods create copies)
 * - Type Safety: All properties are properly typed (PHP 8.4+ features)
 * - Memory Efficiency: Lazy loading for expensive operations
 * - Debuggability: Rich metadata and serialization
 *
 * All concrete node types extend this class:
 * - Expr\Variable
 * - Stmt\Class_
 * - Stmt\Function_
 * - etc.
 *
 * @example Creating a Concrete Node
 * ```php
 * class Variable extends AbstractNode
 * {
 *     public function __construct(
 *         private string $name,
 *         Position $position,
 *         array $attributes = [],
 *     ) {
 *         parent::__construct($position, $attributes);
 *     }
 *
 *     public function getType(): string
 *     {
 *         return 'Expr_Variable';
 *     }
 *
 *     public function children(): array
 *     {
 *         return []; // Variables have no children
 *     }
 *
 *     public function name(): string
 *     {
 *         return $this->name;
 *     }
 * }
 * ```
 *
 * @example Using Immutable Updates
 * ```php
 * $var = new Variable('$user', $position);
 * $analyzed = $var->withAttributes([
 *     'type' => 'string',
 *     'nullable' => false,
 * ]);
 * // $var is unchanged, $analyzed is a new instance
 * ```
 *
 * @package KaririCode\Parser\Ast
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
abstract class AbstractNode implements Node
{
    /**
     * Parent node reference (set by NodeTraverser).
     *
     * Uses weak reference to avoid circular reference memory leaks.
     * Initially null until traversal sets it.
     */
    private ?WeakReference $parentRef = null;

    /**
     * Node attributes (comments, metadata, etc.).
     *
     * Standard attributes:
     * - 'comments': array<Comment> - Associated comments
     * - 'docComment': ?DocComment - PHPDoc block
     * - 'attributes': array<PhpAttribute> - PHP 8.0+ attributes
     * - Custom keys: User-defined metadata
     *
     * Lazy allocated: Only created if accessed.
     */
    private array $attributes;

    /**
     * Creates a new AST node.
     *
     * @param Position $position Node location in source code
     * @param array<string, mixed> $attributes Optional node attributes
     */
    public function __construct(
        private readonly Position $position,
        array $attributes = [],
    ) {
        $this->attributes = $attributes;
    }

    /**
     * Returns the node type identifier.
     *
     * This method MUST be implemented by concrete classes.
     * Type should follow convention: 'Category_NodeName'
     * Examples: 'Expr_Variable', 'Stmt_Class', 'Stmt_Function'
     */
    abstract public function getType(): string;

    /**
     * Returns child nodes.
     *
     * This method MUST be implemented by concrete classes.
     * Return empty array for leaf nodes (no children).
     */
    abstract public function children(): array;

    public function position(): Position
    {
        return $this->position;
    }

    public function parent(): ?Node
    {
        return $this->parentRef?->get();
    }

    public function setParent(?Node $parent): void
    {
        $this->parentRef = $parent !== null ? WeakReference::create($parent) : null;
    }

    public function attributes(): array
    {
        return $this->attributes;
    }

    public function withAttributes(array $attributes): static
    {
        $clone = clone $this;
        $clone->attributes = array_merge($this->attributes, $attributes);

        return $clone;
    }

    public function accept(Visitor $visitor): ?Node
    {
        // Enter phase: visitor can transform or stop
        $result = $visitor->enter($this);

        // Check for control flow
        if ($result === Visitor::STOP_TRAVERSAL) {
            return null; // Signal to stop
        }

        if ($result === Visitor::REMOVE_NODE) {
            return null; // Signal to remove
        }

        // If visitor returned a replacement node, use it
        $node = $result instanceof Node ? $result : $this;

        // Leave phase: post-order processing
        $result = $visitor->leave($node);

        // Check control flow again
        if ($result === Visitor::STOP_TRAVERSAL || $result === Visitor::REMOVE_NODE) {
            return null;
        }

        return $result instanceof Node ? $result : $node;
    }

    public function toArray(): array
    {
        $data = [
            'type' => $this->getType(),
            'position' => $this->position->toArray(),
        ];

        // Add attributes if present
        if (!empty($this->attributes)) {
            $data['attributes'] = $this->serializeAttributes();
        }

        // Add children recursively
        $children = $this->children();
        if (!empty($children)) {
            $data['children'] = $this->serializeChildren($children);
        }

        return $data;
    }

    /**
     * Serializes attributes for toArray().
     *
     * Handles special attribute types:
     * - Objects: Convert to arrays if they have toArray()
     * - Arrays: Recurse
     * - Scalars: Keep as-is
     *
     * @return array<string, mixed> Serialized attributes
     */
    private function serializeAttributes(): array
    {
        $serialized = [];

        foreach ($this->attributes as $key => $value) {
            if (is_object($value) && method_exists($value, 'toArray')) {
                $serialized[$key] = $value->toArray();
            } elseif (is_array($value)) {
                $serialized[$key] = array_map(
                    fn ($item) => is_object($item) && method_exists($item, 'toArray')
                        ? $item->toArray()
                        : $item,
                    $value,
                );
            } else {
                $serialized[$key] = $value;
            }
        }

        return $serialized;
    }

    /**
     * Serializes children for toArray().
     *
     * @param array<string, Node|array<Node>> $children Node children
     *
     * @return array<string, array> Serialized children
     */
    private function serializeChildren(array $children): array
    {
        $serialized = [];

        foreach ($children as $key => $child) {
            if ($child instanceof Node) {
                $serialized[$key] = $child->toArray();
            } elseif (is_array($child)) {
                $serialized[$key] = array_map(
                    fn (Node $node) => $node->toArray(),
                    $child,
                );
            }
        }

        return $serialized;
    }

    /**
     * Returns a human-readable string representation.
     *
     * Format: "NodeType@position"
     * Example: "Expr_Variable@User.php:10:5"
     *
     * @return string Human-readable representation
     */
    public function toString(): string
    {
        return sprintf('%s@%s', $this->getType(), $this->position->toString());
    }

    /**
     * Magic method for string conversion.
     *
     * @return string String representation
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Gets a specific attribute value.
     *
     * @param string $key Attribute key
     * @param mixed $default Default value if not found
     *
     * @return mixed Attribute value or default
     *
     * @example
     * ```php
     * $docComment = $node->getAttribute('docComment');
     * $isStatic = $node->getAttribute('static', false);
     * ```
     */
    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * Checks if an attribute exists.
     *
     * @param string $key Attribute key
     *
     * @return bool True if attribute exists
     *
     * @example
     * ```php
     * if ($node->hasAttribute('docComment')) {
     *     $doc = $node->getAttribute('docComment');
     * }
     * ```
     */
    public function hasAttribute(string $key): bool
    {
        return isset($this->attributes[$key]);
    }

    /**
     * Sets a single attribute (returns new instance).
     *
     * @param string $key Attribute key
     * @param mixed $value Attribute value
     *
     * @return static New instance with attribute set
     *
     * @example
     * ```php
     * $typed = $node->setAttribute('type', 'string');
     * ```
     */
    public function setAttribute(string $key, mixed $value): static
    {
        return $this->withAttributes([$key => $value]);
    }

    /**
     * Removes an attribute (returns new instance).
     *
     * @param string $key Attribute key to remove
     *
     * @return static New instance without attribute
     *
     * @example
     * ```php
     * $clean = $node->removeAttribute('temporary');
     * ```
     */
    public function removeAttribute(string $key): static
    {
        $clone = clone $this;
        unset($clone->attributes[$key]);

        return $clone;
    }

    /**
     * Finds the first ancestor of a specific type.
     *
     * Walks up the parent chain until finding a node of the given type.
     *
     * @param string $type Node type to find (e.g., 'Stmt_Function')
     *
     * @return Node|null Found ancestor or null
     *
     * @example
     * ```php
     * $function = $node->findAncestor('Stmt_Function');
     * if ($function) {
     *     echo "Variable is inside function: {$function->name()}";
     * }
     * ```
     */
    public function findAncestor(string $type): ?Node
    {
        $current = $this->parent();

        while ($current !== null) {
            if ($current->getType() === $type) {
                return $current;
            }
            $current = $current->parent();
        }

        return null;
    }

    /**
     * Finds the first ancestor matching a predicate.
     *
     * @param callable(Node): bool $predicate Test function
     *
     * @return Node|null Found ancestor or null
     *
     * @example
     * ```php
     * // Find enclosing class or trait
     * $container = $node->findAncestorWhere(
     *     fn($n) => $n->getType() === 'Stmt_Class' || $n->getType() === 'Stmt_Trait'
     * );
     * ```
     */
    public function findAncestorWhere(callable $predicate): ?Node
    {
        $current = $this->parent();

        while ($current !== null) {
            if ($predicate($current)) {
                return $current;
            }
            $current = $current->parent();
        }

        return null;
    }

    /**
     * Returns all ancestors (from immediate parent to root).
     *
     * @return array<Node> Ancestor nodes in order (parent, grandparent, ...)
     *
     * @example
     * ```php
     * foreach ($node->ancestors() as $ancestor) {
     *     echo "{$ancestor->getType()}\n";
     * }
     * // Output: Stmt_If, Stmt_Function, Stmt_Class, Program
     * ```
     */
    public function ancestors(): array
    {
        $ancestors = [];
        $current = $this->parent();

        while ($current !== null) {
            $ancestors[] = $current;
            $current = $current->parent();
        }

        return $ancestors;
    }

    /**
     * Checks if this node is inside a specific ancestor type.
     *
     * @param string $type Ancestor type to check
     *
     * @return bool True if inside the given ancestor type
     *
     * @example
     * ```php
     * if ($node->isInside('Stmt_Loop')) {
     *     echo "This code is inside a loop";
     * }
     * ```
     */
    public function isInside(string $type): bool
    {
        return $this->findAncestor($type) !== null;
    }

    /**
     * Returns the depth of this node in the tree.
     *
     * Root nodes have depth 0.
     *
     * @return int Depth (0 for root)
     *
     * @example
     * ```php
     * echo "Node depth: {$node->depth()}";
     * // Output: "Node depth: 5" (5 levels deep)
     * ```
     */
    public function depth(): int
    {
        return count($this->ancestors());
    }
}
