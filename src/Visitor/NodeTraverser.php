<?php

declare(strict_types=1);

namespace KaririCode\Parser\Visitor;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Contract\NodeVisitor;

/**
 * Walks a tree depth-first and calls every visitor on entry to and exit
 * from each node; a node a visitor returns replaces the visited one, and
 * each parent above a replacement is rebuilt around it, so the input tree is
 * never changed.
 *
 * Preconditions: replacement nodes keep spans in the same source.
 *
 * Thread-safety: holds its visitors; the traversal itself keeps no state.
 *
 * Side effects: those of the visitors.
 *
 * Example:
 *
 *     $ast = (new NodeTraverser())->addVisitor(new NameResolver())->traverse($ast);
 *
 * References: nikic/php-parser NodeTraverser, the model. ARFA 1.3 P1: trees
 * are replaced, never mutated.
 */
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
