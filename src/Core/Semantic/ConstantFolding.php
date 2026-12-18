<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\CoalesceNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\TernaryNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ConstantTruth;

/**
 * What Zend keeps of `?:` and `??` when it evaluates an expression as a
 * constant (zend_eval_const_expr()): the branch a constant condition takes,
 * the left side of `??` when it is a constant other than null, its right
 * side after null. Zend neither evaluates nor compiles the side it drops,
 * so nothing there is an error: `const X = true ? 1 : $x;` compiles. The
 * constants are those ConstantTruth knows, a subset of what Zend folds; for
 * another condition both sides are kept, as Zend keeps them when it cannot
 * fold it (ADR-016 amendment).
 *
 * Zend evaluates so the initializers of declarations (constants, defaults,
 * enum cases, attribute arguments) and, where it compiles runtime code, an
 * array literal's elements, a static variable's initializer and the
 * conditions of `switch` and `match`; elsewhere it compiles both sides.
 *
 * Preconditions: the tree comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: ConstantFolding::kept($ternary) === [$ternary->elseBranch()] for `false ? $x : 1`.
 * References: zend_compile.c, zend_eval_const_expr() (php-src 8.4–8.6).
 *
 * @internal
 */
final class ConstantFolding
{
    private function __construct() {}

    /**
     * The children of $node Zend keeps once it folds its condition or left
     * side; null when the parser does not know that it folds them.
     *
     * @return list<Node>|null
     */
    public static function kept(TernaryNode|CoalesceNode $node): ?array
    {
        if ($node instanceof CoalesceNode) {
            return self::coalesced($node);
        }

        return match (ConstantTruth::of($node->condition())) {
            null  => null,
            true  => [$node->thenBranch() ?? $node->condition()],
            false => [$node->elseBranch()],
        };
    }

    /** @return list<Node>|null */
    private static function coalesced(CoalesceNode $node): ?array
    {
        $left = $node->left();

        if (self::isNull($left)) {
            return [$node->right()];
        }

        return ConstantTruth::of($left) === null ? null : [$left];
    }

    private static function isNull(Node $node): bool
    {
        return $node instanceof LiteralNode ? $node->literalKind() === TokenKind::KwNull : $node instanceof NameNode && \strtolower($node->name()) === '\\null';
    }
}
