<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;

/**
 * The scalar Zend's compiler folds an expression into as it compiles it:
 * a number, a string, true, false, null or __LINE__, `\true` and the like,
 * a number after a sign, `+`, `-`, `*`, `/` and `%` of numbers as PHP
 * computes them, and `.` of such scalars. Zend leaves to run time an
 * operation that would throw (zend_binary_op_produces_error()): a
 * division by zero, `%` of a number that is no integer. It also folds
 * `**`, shifts, bitwise and logical operators, comparisons, `!`, `~`, `@`,
 * true, false, null and numeric strings as operands of arithmetic, and the
 * persistent constants of the running build; this class does not, and
 * knows no value there (null), so the code is accepted.
 *
 * Preconditions: the tree comes from PhpParser.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: FoldedScalar::name($node) === 'int' for `1 + 1`.
 * References: zend_compile.c, zend_try_ct_eval_binary_op(),
 * zend_try_ct_eval_unary_pm(); zend_ast.c, zend_ast_create_concat_op()
 * (php-src 8.4–8.6).
 *
 * @internal
 */
final class FoldedScalar
{
    /** The literals Zend's parser keeps as values (ZEND_AST_ZVAL): numbers and strings. */
    private const array VALUE_LITERALS = ['LiteralInteger' => true, 'LiteralFloat' => true, 'LiteralString' => true, 'LiteralEncapsedString' => true];

    /** The constants Zend folds by their qualified name (zend_get_special_const()), by their value's name. */
    private const array SPECIAL_CONSTANTS = ['\\true' => 'true', '\\false' => 'false', '\\null' => 'null'];

    private function __construct() {}

    /**
     * zend_zval_value_name() of the scalar Zend folds $node into: its type,
     * `true` or `false` for a boolean; null when it folds none.
     */
    public static function name(Node $node): ?string
    {
        if ($node instanceof Expr\UnaryNode || ($node instanceof Expr\BinaryNode && $node->operator() !== TokenKind::Concat)) {
            $number = self::number($node);

            return $number === null ? null : \get_debug_type($number);
        }

        return match (true) {
            $node instanceof Expr\BinaryNode => self::name($node->left()) !== null && self::name($node->right()) !== null ? 'string' : null,
            $node instanceof Expr\NameNode => self::SPECIAL_CONSTANTS[\strtolower($node->name())] ?? null,
            $node instanceof Expr\LiteralNode => self::literalName($node),
            default => null,
        };
    }

    /**
     * Whether Zend's parser keeps $node as a value (ZEND_AST_ZVAL): a number
     * or a string literal, or `.` of two of them, which it folds as it builds
     * the tree (zend_ast_create_concat_op()). True, false and null are
     * constants there, and __LINE__ a magic constant.
     */
    public static function isLiteral(Node $node): bool
    {
        if ($node instanceof Expr\BinaryNode) {
            return $node->operator() === TokenKind::Concat && self::isLiteral($node->left()) && self::isLiteral($node->right());
        }

        return $node instanceof Expr\LiteralNode && isset(self::VALUE_LITERALS[$node->literalKind()->name]);
    }

    private static function literalName(Expr\LiteralNode $node): ?string
    {
        return match ($node->literalKind()) {
            TokenKind::LiteralInteger, TokenKind::LiteralFloat, TokenKind::MagicLine => \get_debug_type(self::number($node)),
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => 'string',
            TokenKind::KwTrue => 'true',
            TokenKind::KwFalse => 'false',
            TokenKind::KwNull => 'null',
            default => null,
        };
    }

    /** The number Zend folds $node into; null when it folds none. */
    private static function number(Node $node): int|float|null
    {
        return match (true) {
            $node instanceof Expr\LiteralNode => self::literalNumber($node),
            $node instanceof Expr\UnaryNode => self::signed($node),
            $node instanceof Expr\BinaryNode => self::binary($node),
            default => null,
        };
    }

    private static function literalNumber(Expr\LiteralNode $node): int|float|null
    {
        return match ($node->literalKind()) {
            TokenKind::LiteralInteger => self::integer($node->value()),
            TokenKind::LiteralFloat => (float) \str_replace(search: '_', replace: '', subject: $node->value()),
            TokenKind::MagicLine => $node->span()->start->line,
            default => null,
        };
    }

    /** A number after `+` or `-` (zend_try_ct_eval_unary_pm()). */
    private static function signed(Expr\UnaryNode $node): int|float|null
    {
        $operator = $node->operator();
        $operand  = $operator === TokenKind::Minus || $operator === TokenKind::Plus ? self::number($node->operand()) : null;

        return $operand === null || $operator === TokenKind::Plus ? $operand : -$operand;
    }

    private static function binary(Expr\BinaryNode $node): int|float|null
    {
        $left  = self::number($node->left());
        $right = $left === null ? null : self::number($node->right());

        return $left === null || $right === null ? null : self::arithmetic(operator: $node->operator(), left: $left, right: $right);
    }

    /** `left operator right` as PHP computes it, a float as soon as one side is; null where Zend leaves it to run time. */
    private static function arithmetic(TokenKind $operator, int|float $left, int|float $right): int|float|null
    {
        if ($operator === TokenKind::Percent) {
            return self::modulo(left: self::long($left), right: self::long($right));
        }
        if (\is_float($left) || \is_float($right)) {
            return self::floatArithmetic(operator: $operator, left: (float) $left, right: (float) $right);
        }

        return match ($operator) {
            TokenKind::Plus => $left + $right,
            TokenKind::Minus => $left - $right,
            TokenKind::Asterisk => $left * $right,
            TokenKind::Slash => $right === 0 ? null : $left / $right,
            default => null,
        };
    }

    private static function floatArithmetic(TokenKind $operator, float $left, float $right): ?float
    {
        return match ($operator) {
            TokenKind::Plus => $left + $right,
            TokenKind::Minus => $left - $right,
            TokenKind::Asterisk => $left * $right,
            TokenKind::Slash => $right === 0.0 ? null : $left / $right,
            default => null,
        };
    }

    /** An integer literal, decimal, hexadecimal, octal or binary; beyond PHP_INT_MAX a float, as Zend's lexer reads it. */
    private static function integer(string $value): int|float
    {
        $digits = \str_replace(search: '_', replace: '', subject: $value);
        $prefix = \strtolower(\substr(string: $digits, offset: 0, length: 2));

        // hexdec(), bindec() and octdec() read their prefix, `0o` among them.
        return match (true) {
            $prefix === '0x' => \hexdec($digits),
            $prefix === '0b' => \bindec($digits),
            $digits[0] === '0' => \octdec($digits),
            default => self::decimal($digits),
        };
    }

    private static function decimal(string $digits): int|float
    {
        $number = \filter_var($digits, \FILTER_VALIDATE_INT);

        return $number === false ? (float) $digits : $number;
    }

    /** `%` of two integers; null when one is none or the divisor is zero, which Zend leaves to run time. */
    private static function modulo(?int $left, ?int $right): ?int
    {
        return $left === null || $right === null || $right === 0 ? null : $left % $right;
    }

    /**
     * The integer `%` takes $number for (zend_is_op_long_compatible()): an
     * integer, or a float without a fraction in an integer's range; null
     * for any other float.
     */
    private static function long(int|float $number): ?int
    {
        if (\is_int($number)) {
            return $number;
        }

        return \fmod($number, 1.0) === 0.0 && $number >= -9.2233720368547758E18 && $number < 9.2233720368547758E18 ? (int) $number : null;
    }
}
