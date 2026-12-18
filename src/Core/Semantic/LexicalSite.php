<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;

/**
 * Retains AST identity alongside a lexical scope.
 *
 * Preconditions: node belongs to the indexed source unit.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: retrieve the namespace at a particular call expression.
 * References: identity-based AST annotations.
 *
 * @experimental
 */
final readonly class LexicalSite
{
    public function __construct(public Node $node, public LexicalScope $scope) {}
}
