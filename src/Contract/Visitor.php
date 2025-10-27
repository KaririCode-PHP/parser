<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

/**
 * Visitor interface for traversing and transforming the Abstract Syntax Tree (AST).
 *
 * The Visitor pattern enables separation of concerns between AST structure and operations
 * performed on it. This design allows:
 * - Adding new operations without modifying node classes
 * - Composing multiple transformations via visitor chains
 * - Maintaining clean node classes focused on structure.
 * - Implementing complex analyses without polluting the AST
 *
 * KaririCode\Parser Visitor Protocol:
 * 1. NodeTraverser starts at root node
 * 2. Calls enter() on visitor before descending into children
 * 3. Visitor can: return null (continue), replacement node, STOP_TRAVERSAL, or REMOVE_NODE
 * 4. Traverser recurses into children (unless stopped)
 * 5. Calls leave() on visitor after all children processed.
 * 6. Visitor can perform post-order operations
 *
 * Advantages over nikic/php-parser Visitor:
 * - Type-safe return values (Node|null vs mixed)
 * - Clear control flow constants (STOP_TRAVERSAL, REMOVE_NODE)
 * - Separate enter/leave methods (vs enterNode/leaveNode verbosity)
 * - Support for async visitors (future: enterAsync/leaveAsync)
 *
 * @example Basic Visitor (Name Resolution)
 *
 * ```php
 * class NameResolver implements Visitor
 * {
 *     private array $namespaceStack = [];
 *
 *     public function enter(Node $node): ?Node
 *     {
 *         if ($node instanceof Namespace_) {
 *             $this->namespaceStack[] = $node->name();
 *         }
 *
 *         if ($node instanceof Name && !$node->isFullyQualified()) {
 *             return new FullyQualified(
 *                 array_merge($this->namespaceStack, $node->parts()),
 *                 $node->position()
 *             );
 *         }
 *
 *         return null; // Continue unchanged
 *     }
 *
 *     public function leave(Node $node): ?Node
 *     {
 *         if ($node instanceof Namespace_) {
 *             array_pop($this->namespaceStack);
 *         }
 *         return null;
 *     }
 * }
 * ```
 *
 * @example Dead Code Elimination
 * ```php
 * class DeadCodeEliminator implements Visitor
 * {
 *     public function enter(Node $node): Node|int|null
 *     {
 *         // Remove unreachable code after return
 *         if ($node instanceof Return_) {
 *             $parent = $node->parent();
 *             if ($parent instanceof Block) {
 *                 $stmts = $parent->statements();
 *                 $returnIndex = array_search($node, $stmts, true);
 *                 if ($returnIndex !== false && $returnIndex < count($stmts) - 1) {
 *                     // Mark subsequent statements for removal
 *                     return $node; // Return the return statement unchanged
 *                 }
 *             }
 *         }
 *         return null;
 *     }
 *
 *     public function leave(Node $node): Node|int|null
 *     {
 *         return null;
 *     }
 * }
 * ```
 *
 * @example Metric Collection
 * ```php
 * class ComplexityCalculator implements Visitor
 * {
 *     private int $complexity = 1; // Base complexity
 *
 *     public function enter(Node $node): ?Node
 *     {
 *         // Add complexity for control structures
 *         if ($node instanceof If_ || $node instanceof While_ ||
 *             $node instanceof For_ || $node instanceof Foreach_) {
 *             $this->complexity++;
 *         }
 *
 *         // Add complexity for logical operators
 *         if ($node instanceof BinaryOp &&
 *             in_array($node->operator(), ['&&', '||'])) {
 *             $this->complexity++;
 *         }
 *
 *         return null;
 *     }
 *
 *     public function leave(Node $node): ?Node
 *     {
 *         return null;
 *     }
 *
 *     public function getComplexity(): int
 *     {
 *         return $this->complexity;
 *     }
 * }
 * ```
 * @package KaririCode\Parser\Contract
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 *
 * @see NodeTraverser For tree traversal orchestration
 * @see Node::accept() For visitor acceptance protocol
 */
interface Visitor
{
    /**
     * Control flow constant: Stop traversal entirely.
     *
     * When returned from `enter()` or `leave()`, the traverser immediately stops
     * processing the entire tree. Use for:
     * - Early exit optimizations: Found what we need, stop searching
     * - Error conditions: Invalid AST structure detected
     * - Resource limits: Timeout or memory limit reached
     *
     * Note: Partial results from previous nodes remain intact.
     *
     * @var int
     */
    public const STOP_TRAVERSAL = 1;

    /**
     * Control flow constant: Remove current node from parent.
     *
     * When returned from `enter()` or `leave()`, the node is removed from its
     * parent's children array. Use for:
     * - Dead code elimination: Remove unreachable statements
     * - Comment stripping: Remove comment nodes
     * - Feature flags: Remove disabled code paths
     *
     * Warning: Removing nodes can break AST semantics. Validate before removing.
     *
     * @var int
     */
    public const REMOVE_NODE = 2;

    /**
     * Called when entering a node during tree traversal (pre-order).
     *
     * This method is invoked *BEFORE* descending into the node's children, enabling:
     * - Pre-order transformations: Modify node before children are processed
     * - Context tracking: Push context onto stack before entering scope
     * - Early pruning: Skip subtrees by returning STOP_TRAVERSAL
     * - Node replacement: Return new node to replace current one
     *
     * Return Value Semantics:
     * - null: Continue traversal unchanged (most common)
     * - Node: Replace current node with returned node
     * - STOP_TRAVERSAL: Stop entire tree traversal immediately
     * - REMOVE_NODE: Remove this node from parent (use cautiously)
     *
     * Performance: O(1) per call, O(n) total for n nodes
     *
     * @param Node $node Current node being visited
     *
     * @return Node|int|null
     *   - null: Continue unchanged
     *   - Node: Replacement node
     *   - STOP_TRAVERSAL: Stop traversal
     *   - REMOVE_NODE: Remove node
     *
     * @example Context Tracking
     * ```php
     * public function enter(Node $node): ?Node
     * {
     *     if ($node instanceof Function_) {
     *         $this->scopeStack[] = new Scope($node);
     *     }
     *     return null;
     * }
     * ```
     *
     * @example Node Replacement
     * ```php
     * public function enter(Node $node): ?Node
     * {
     *     if ($node instanceof Variable && $node->name() === '$this') {
     *         return new Variable('$self', $node->position());
     *     }
     *     return null;
     * }
     * ```
     *
     * @example Early Exit
     * ```php
     * public function enter(Node $node): Node|int|null
     * {
     *     if ($node instanceof Target && $this->found($node)) {
     *         $this->result = $node;
     *         return self::STOP_TRAVERSAL; // Found it, stop searching
     *     }
     *     return null;
     * }
     * ```
     */
    public function enter(Node $node): Node|int|null;

    /**
     * Called when leaving a node during tree traversal (post-order).
     *
     * This method is invoked *AFTER* all children have been processed, enabling:
     * - Post-order transformations: Modify node after children are done
     * - Context cleanup: Pop context from stack after leaving scope
     * - Bottom-up analysis: Aggregate data from children
     * - Final validation: Check node invariants after modifications
     *
     * Return Value Semantics:
     * - Same as enter(): null, Node, STOP_TRAVERSAL, or REMOVE_NODE
     * - Note: Returning STOP_TRAVERSAL in leave() stops traversal of siblings/ancestors
     *
     * Use Cases:
     * - Constant folding: 2 + 3 -> 5 (after evaluating children)
     * - Type inference: Infer type from children's types
     * - Code metrics: Aggregate complexity from nested structures
     * - Scope cleanup: Remove scope after processing function body
     *
     * Performance: O(1) per call, O(n) total for n nodes
     *
     * @param Node $node Current node being left
     *
     * @return Node|int|null
     *   - null: Continue unchanged
     *   - Node: Replacement node
     *   - STOP_TRAVERSAL: Stop traversal
     *   - REMOVE_NODE: Remove node
     *
     * @example Constant Folding
     * ```php
     * public function leave(Node $node): ?Node
     * {
     *     if ($node instanceof BinaryOp &&
     *         $node->left() instanceof IntLiteral &&
     *         $node->right() instanceof IntLiteral) {
     *         $result = match($node->operator()) {
     *             '+' => $node->left()->value() + $node->right()->value(),
     *             '-' => $node->left()->value() - $node->right()->value(),
     *             '*' => $node->left()->value() * $node->right()->value(),
     *             default => null,
     *         };
     *         if ($result !== null) {
     *             return new IntLiteral($result, $node->position());
     *         }
     *     }
     *     return null;
     * }
     * ```
     *
     * @example Scope Cleanup
     * ```php
     * public function leave(Node $node): ?Node
     * {
     *     if ($node instanceof Function_) {
     *         array_pop($this->scopeStack);
     *     }
     *     return null;
     * }
     * ```
     *
     * @example Type Aggregation
     * ```php
     * public function leave(Node $node): ?Node
     * {
     *     if ($node instanceof Return_) {
     *         $this->returnTypes[] = $this->inferType($node->expr());
     *     }
     *     return null;
     * }
     * ```
     */
    public function leave(Node $node): Node|int|null;

    /**
     * Called before starting tree traversal (optional lifecycle hook).
     *
     * This method allows visitors to perform initialization before any nodes are visited:
     * - Initialize state: Reset counters, clear caches
     * - Validate input: Check AST preconditions
     * - Setup resources: Open files, connect to databases
     *
     * Default implementation does nothing (no-op).
     *
     * @param array<Node> $nodes Root nodes to be traversed
     *
     * @example Initialize State
     * ```php
     * public function beforeTraverse(array $nodes): void
     * {
     *     $this->count = 0;
     *     $this->errors = [];
     *     $this->scopeStack = [];
     * }
     * ```
     */
    public function beforeTraverse(array $nodes): void;

    /**
     * Called after completing tree traversal (optional lifecycle hook).
     *
     * This method allows visitors to perform cleanup and finalization:
     * - Aggregate results: Collect metrics, generate reports
     * - Validate output: Check post-conditions
     * - Cleanup resources: Close files, disconnect from databases
     *
     * Default implementation does nothing (no-op).
     *
     * @param array<Node> $nodes Root nodes that were traversed
     *
     * @example Aggregate Results
     * ```php
     * public function afterTraverse(array $nodes): void
     * {
     *     $this->report = [
     *         'total_nodes' => $this->count,
     *         'errors' => $this->errors,
     *         'warnings' => $this->warnings,
     *     ];
     * }
     * ```
     */
    public function afterTraverse(array $nodes): void;

    /**
     * Returns visitor priority for ordering multiple visitors.
     *
     * When multiple visitors are added to NodeTraverser, they execute in priority order:
     * - Higher priority runs first
     * - Default priority: 0
     * - Range: -100 to 100 (by convention)
     *
     * Use cases:
     * - Dependencies: NameResolver (priority 50) before TypeChecker (priority 0)
     * - Optimization order: DeadCodeEliminator (priority 10) before ConstantFolder (priority 0)
     * - Cleanup: CommentStripper (priority -50) runs last
     *
     * @return int Priority value (-100 to 100, default 0)
     *
     * @example
     * ```php
     * class NameResolver implements Visitor
     * {
     *     public function priority(): int
     *     {
     *         return 50; // Run before type checking
     *     }
     * }
     * ```
     */
    public function priority(): int;
}
