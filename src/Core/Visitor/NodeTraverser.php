<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Visitor;

use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Contract\TraversalLifecycle;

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
 * ```php
 * use KaririCode\Parser\Contract\NodeVisitor;
 * use KaririCode\Parser\Core\AST\Node;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\NodeTraverser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $ast = (new PhpParser())->parse('<?php echo $total + $tax;')->ast;
 * assert($ast !== null);
 * $counter = new class implements NodeVisitor {
 *     public int $variables = 0;
 *
 *     public function enterNode(Node $node): ?Node
 *     {
 *         $this->variables += $node->kind() === NodeKind::Variable ? 1 : 0;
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
 * $same = (new NodeTraverser())->addVisitor($counter)->traverse($ast);
 *
 * assert($counter->variables === 2 && $same === $ast);
 * ```
 *
 * References: nikic/php-parser NodeTraverser, the model. ARFA 1.3 P1: trees
 * are replaced, never mutated.
 *
 * @api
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
        $this->beginTraversal();

        try {
            return $this->visitNode($node);
        } finally {
            $this->endTraversal();
        }
    }

    /**
     * @param list<Node> $nodes
     * @return list<Node>
     */
    public function traverseArray(array $nodes): array
    {
        $this->beginTraversal();

        try {
            $result = [];

            foreach ($nodes as $node) {
                $result[] = $this->visitNode($node);
            }

            return $result;
        } finally {
            $this->endTraversal();
        }
    }

    private function beginTraversal(): void
    {
        foreach ($this->visitors as $visitor) {
            if ($visitor instanceof TraversalLifecycle) {
                $visitor->beginTraversal();
            }
        }
    }

    private function endTraversal(): void
    {
        foreach ($this->visitors as $visitor) {
            if ($visitor instanceof TraversalLifecycle) {
                $visitor->endTraversal();
            }
        }
    }

    private function visitNode(Node $node): Node
    {
        foreach ($this->visitors as $visitor) {
            $node = $visitor->enterNode($node) ?? $node;
        }

        /** @var \SplObjectStorage<Node, Node> $replacements PHP has no syntax for the type arguments of new SplObjectStorage() (E-077). */
        $replacements = new \SplObjectStorage();

        foreach ($node->children() as $child) {
            $visited = $this->visitNode($child);

            if ($visited !== $child) {
                $replacements[$child] = $visited;
            }
        }

        if ($replacements->count() > 0) {
            $node = self::rebuild($node, $replacements);

            if ($node instanceof InterpolatedStringNode) {
                $node = $node->withAttribute('interpolationModified', true);
            }
        }

        foreach ($this->visitors as $visitor) {
            $node = $visitor->leaveNode($node) ?? $node;
        }

        return $node;
    }

    /**
     * A copy of $node whose properties hold the replacements instead of the
     * children they replace. Nodes keep their children in readonly
     * properties, which reflection may initialise on an instance created
     * without its constructor.
     *
     * @template T of Node
     * @param T                             $node
     * @param \SplObjectStorage<Node, Node> $replacements
     * @return T
     */
    private static function rebuild(Node $node, \SplObjectStorage $replacements): Node
    {
        $class = new \ReflectionClass($node);
        $copy  = $class->newInstanceWithoutConstructor();

        for ($type = $class; $type !== false; $type = $type->getParentClass()) {
            foreach ($type->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $type->getName() && !$property->isStatic() && $property->isInitialized($node)) {
                    $property->setValue($copy, self::substitute($property->getValue($node), $replacements));
                }
            }
        }

        return $copy;
    }

    /** @param \SplObjectStorage<Node, Node> $replacements */
    private static function substitute(mixed $value, \SplObjectStorage $replacements): mixed
    {
        if ($value instanceof Node) {
            return isset($replacements[$value]) ? $replacements[$value] : $value;
        }

        if (\is_array($value)) {
            return array_map(static fn(mixed $item): mixed => self::substitute($item, $replacements), $value);
        }

        return $value;
    }
}
