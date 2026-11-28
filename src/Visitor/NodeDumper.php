<?php

declare(strict_types=1);

namespace KaririCode\Parser\Visitor;

use KaririCode\Parser\AST\Node;

// ── Node Dumper ──────────────────────────────────────────────────────
//
// Human-readable AST dump for debugging. Equivalent to
// nikic/PHP-Parser's NodeDumper.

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
