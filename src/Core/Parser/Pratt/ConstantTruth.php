<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;

/**
 * The truth of an expression Zend's compiler evaluates while it compiles:
 * literals, `true`, `false` and `null`, `__LINE__`, an empty array, `!`, a
 * sign before a number, and `&&`, `||`, `and`, `or` and `xor` over those.
 * Zend compiles neither side of `&&` nor `||` it does not need when the
 * other is such a constant (zend_compile_short_circuiting()), so what is
 * wrong in that side is never reported (ADR-016 amendment); in a constant
 * expression it drops the branch of `?:` and the right side of `??` that
 * such a constant decides (ConstantFolding).
 *
 * The set is a subset of what Zend folds: an expression outside it has no
 * truth here (null), and the parser checks its operand as usual. Zend
 * also folds arithmetic, comparisons, `~`, a sign before a numeric string,
 * an array of constants, the other magic constants and, outside a
 * namespace, the persistent constants of the running build; this class
 * does not.
 *
 * A chain of `&&` asks for the truth of the chain before each operator:
 * the parser keeps the truth of the last operator it built and passes it
 * to decided(), so the chain costs one fold per operator.
 *
 * Preconditions: none.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: ConstantTruth::of($left) === false for the left side of `0 && $x`.
 * References: zend_compile.c, zend_compile_short_circuiting() and
 * zend_try_ct_eval_*() (php-src).
 *
 * @internal
 */
final class ConstantTruth
{
    private const array RADIX_PREFIXES = ['0x' => true, '0X' => true, '0b' => true, '0B' => true, '0o' => true, '0O' => true];

    private const array SPECIAL_NAMES = ['\\true' => true, '\\false' => false, '\\null' => false];

    /** The operators that combine two truths, by token kind name. */
    private const array LOGICAL = ['BoolAnd' => true, 'KwAnd' => true, 'BoolOr' => true, 'KwOr' => true, 'KwXor' => true];

    private function __construct() {}

    /** The value of $node as a boolean when Zend knows it at compile time; null otherwise. */
    public static function of(Node $node): ?bool
    {
        return match (true) {
            $node instanceof Expr\LiteralNode => self::literal($node),
            $node instanceof Expr\NameNode    => self::SPECIAL_NAMES[\strtolower($node->name())] ?? null,
            $node instanceof Expr\UnaryNode   => self::unary($node),
            $node instanceof Expr\BinaryNode  => isset(self::LOGICAL[$node->operator()->name]) ? self::decided(operator: $node->operator(), left: self::of($node->left()), right: $node->right()) : null,
            // An empty array is a constant (zend_try_ct_eval_array()), and false.
            $node instanceof Expr\ArrayLiteralNode => $node->items() === [] ? false : null,
            default                           => null,
        };
    }

    /**
     * The truth of `left operator right` for `&&`, `||`, `and`, `or` or
     * `xor`, the truth of its left side known: `&&` and `||` are decided by
     * their left side, or by both; `xor` by both. A left side with no truth
     * leaves none to the whole, as Zend compiles it to a temporary.
     */
    public static function decided(TokenKind $operator, ?bool $left, Node $right): ?bool
    {
        if ($left === null || ($operator !== TokenKind::KwXor && $left === ($operator === TokenKind::BoolOr || $operator === TokenKind::KwOr))) {
            return $left;
        }

        $truth = self::of($right);

        return $truth === null || $operator !== TokenKind::KwXor ? $truth : $left !== $truth;
    }

    private static function literal(Expr\LiteralNode $node): ?bool
    {
        $value = $node->value();

        return match ($node->literalKind()) {
            TokenKind::LiteralInteger => self::integer($value),
            TokenKind::LiteralFloat   => (float) \str_replace(search: '_', replace: '', subject: $value) !== 0.0,
            TokenKind::LiteralString  => self::string($value),
            // A line number: 1 or more (zend_try_ct_eval_magic_const()).
            TokenKind::KwTrue, TokenKind::MagicLine => true,
            TokenKind::KwFalse, TokenKind::KwNull => false,
            default                   => null,
        };
    }

    /** A decimal, hexadecimal, octal or binary integer is false when every digit is zero. */
    private static function integer(string $value): bool
    {
        $digits = \str_replace(search: '_', replace: '', subject: $value);

        if (isset(self::RADIX_PREFIXES[\substr(string: $digits, offset: 0, length: 2)])) {
            $digits = \substr($digits, 2);
        }

        return \ltrim($digits, '0') !== '';
    }

    /** A quoted string with no escape: false when empty or "0". */
    private static function string(string $value): ?bool
    {
        $content = \substr(string: $value, offset: 1, length: -1);

        if (($value[0] !== '\'' && $value[0] !== '"') || \str_contains($content, '\\')) {
            return null;
        }

        return $content !== '' && $content !== '0';
    }

    private static function unary(Expr\UnaryNode $node): ?bool
    {
        $operand = $node->operand();

        return match ($node->operator()) {
            TokenKind::BoolNot => ($truth = self::of($operand)) === null ? null : !$truth,
            TokenKind::Minus, TokenKind::Plus => $operand instanceof Expr\LiteralNode && ($operand->literalKind() === TokenKind::LiteralInteger || $operand->literalKind() === TokenKind::LiteralFloat)
                ? self::literal($operand)
                : null,
            default => null,
        };
    }
}
