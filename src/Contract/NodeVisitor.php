<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;

/**
 * A visitor NodeTraverser calls on the way into and out of every node; a
 * returned node replaces the visited one, null keeps it.
 *
 * Preconditions: replacement nodes keep spans that point into the same
 * source.
 *
 * Thread-safety: an implementation may keep state for one traversal.
 *
 * Side effects: those of the visitor.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Contract\NodeVisitor;
 * use KaririCode\Parser\Core\AST\Expr\VariableNode;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\NodeTraverser;
 *
 * $collector = new class implements NodeVisitor {
 *     public array $variables = [];
 *
 *     public function enterNode(Node $node): ?Node
 *     {
 *         if ($node instanceof VariableNode) {
 *             $this->variables[] = $node->name();
 *         }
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
 * $ast = (new PhpParser())->parse('<?php $total = $price * $quantity;')->ast;
 * assert($ast !== null);
 * (new NodeTraverser())->addVisitor($collector)->traverse($ast);
 * assert(count($collector->variables) === 3);
 * ```
 *
 * References: ADR-001 §4 (file structure). ARFA 1.3 P1: trees replaced,
 * never mutated.
 *
 * @api
 */
interface NodeVisitor
{
    public function enterNode(Node $node): ?Node;

    public function leaveNode(Node $node): ?Node;
}
