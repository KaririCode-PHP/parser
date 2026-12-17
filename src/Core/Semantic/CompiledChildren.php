<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Node;

/**
 * Lists the children of a node that PHP compiles: all of them but the
 * right side of `&&`, `||`, `and` or `or` that a constant left side
 * decides, which the parser marks `uncompiledRight`. Zend compiles neither
 * that side nor anything in it (zend_compile_short_circuiting()), so the
 * passes that check compiled code do not look there (ADR-016 amendment).
 *
 * Preconditions: the tree comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: foreach (CompiledChildren::of($node) as $child) { ... }
 * References: zend_compile.c, zend_compile_short_circuiting() (php-src).
 *
 * @internal
 */
final class CompiledChildren
{
    private function __construct() {}

    /** @return list<Node> */
    public static function of(Node $node): array
    {
        return $node instanceof BinaryNode && $node->attribute('uncompiledRight') === true ? [$node->left()] : $node->children();
    }
}
