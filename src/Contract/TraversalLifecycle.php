<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

/**
 * Gives a stateful visitor the lifetime of a complete traversal, including
 * traversals of multiple sibling roots.
 *
 * Preconditions: called by NodeTraverser around its traversal.
 *
 * Thread-safety: one traversal per visitor instance.
 *
 * Side effects: implementation-specific state initialization and cleanup.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\NodeVisitor;
 * use KaririCode\Parser\Contract\TraversalLifecycle;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\NodeTraverser;
 *
 * $counter = new class implements NodeVisitor, TraversalLifecycle {
 *     public int $nodes = 0;
 *
 *     public function beginTraversal(): void
 *     {
 *         $this->nodes = 0;
 *     }
 *
 *     public function endTraversal(): void {}
 *
 *     public function enterNode(Node $node): ?Node
 *     {
 *         ++$this->nodes;
 *
 *         return null;
 *     }
 *
 *     public function leaveNode(Node $node): ?Node
 *     {
 *         return null;
 *     }
 * };
 *
 * $ast = (new PhpParser())->parse('<?php $total;')->ast;
 * assert($ast !== null);
 * $traverser = (new NodeTraverser())->addVisitor($counter);
 * $traverser->traverse($ast);
 * $traverser->traverse($ast);
 * assert($counter->nodes === 3);
 * ```
 *
 * References: NodeVisitor; ARFA 1.3 P1: transformations do not mutate input.
 *
 * @api
 */
interface TraversalLifecycle extends NodeVisitor
{
    public function beginTraversal(): void;

    public function endTraversal(): void;
}
