<?php

declare(strict_types=1);

namespace KaririCode\Parser\Visitor;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Contract\NodeVisitor;

// ── Node Traverser ───────────────────────────────────────────────────
//
// Depth-first AST traversal with enter/leave visitor hooks.
// Modeled after nikic/PHP-Parser's NodeTraverser but immutable:
// visitor returns signal whether to continue, skip children,
// or replace the node.

final class NodeTraverser
{
    /** @var list<NodeVisitor> */
    private array $visitors = [];

    public function addVisitor(NodeVisitor $visitor): self
    {
        $this->visitors[] = $visitor;

        return $this;
    }

    public function traverse(Node $node): Node
    {
        return $this->visitNode($node);
    }

    /**
     * @param list<Node> $nodes
     * @return list<Node>
     */
    public function traverseArray(array $nodes): array
    {
        $result = [];

        foreach ($nodes as $node) {
            $result[] = $this->visitNode($node);
        }

        return $result;
    }

    private function visitNode(Node $node): Node
    {
        // Enter phase
        foreach ($this->visitors as $visitor) {
            $replacement = $visitor->enterNode($node);

            if ($replacement !== null) {
                $node = $replacement;
            }
        }

        // Recurse into children
        foreach ($node->children() as $child) {
            $this->visitNode($child);
        }

        // Leave phase
        foreach ($this->visitors as $visitor) {
            $replacement = $visitor->leaveNode($node);

            if ($replacement !== null) {
                $node = $replacement;
            }
        }

        return $node;
    }
}
