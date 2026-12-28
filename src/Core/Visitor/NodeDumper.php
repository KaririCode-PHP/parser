<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Visitor;

use KaririCode\Parser\Core\AST\Node;

/**
 * Renders a tree as indented text, one node per line with its kind and
 * span, for debugging and test failure messages.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Visitor\NodeDumper;
 *
 * $ast = (new PhpParser())->parse('<?php echo $total;')->ast;
 * assert($ast !== null);
 *
 * $dump = (new NodeDumper())->dump($ast);
 *
 * assert(str_contains($dump, "\n  Echo_ @ 1:6"));
 * assert(str_contains($dump, "\n    Variable @ 1:11"));
 * ```
 *
 * References: nikic/php-parser NodeDumper, the model. ARFA 1.3 P5: the tree
 * can be inspected.
 *
 * @api
 */
final class NodeDumper
{
    public function dump(Node $node, int $indent = 0): string
    {
        $prefix  = str_repeat('  ', $indent);
        $kind    = $node->kind()->name;
        $span    = $node->span();
        $output  = sprintf(
            "%s%s @ %d:%d–%d:%d\n",
            $prefix,
            $kind,
            $span->start->line,
            $span->start->column,
            $span->end->line,
            $span->end->column,
        );

        foreach ($node->children() as $child) {
            $output .= $this->dump($child, $indent + 1);
        }

        return $output;
    }
}
