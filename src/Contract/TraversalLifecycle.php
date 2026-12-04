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
 *     $visitor->beginTraversal();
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
