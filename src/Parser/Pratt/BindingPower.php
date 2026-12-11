<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Pratt;

use KaririCode\Parser\Enum\OperatorAssociativity;
use KaririCode\Parser\Enum\TokenKind;

// ── Binding Power — Pratt TDOP ───────────────────────────────────────
//
// ADR-001 §3.3. Higher binding power = tighter binding. The ordering
// mirrors the %left/%right/%precedence list of zend_language_parser.y
// (PHP 8.x), verified against nikic/php-parser as a reference oracle
// (tests/Integration/PrecedenceConformanceTest).
//
// PHP 8.0 moved "." below "+"/"-" and "<<"/">>" (RFC: Change the
// precedence of the concatenation operator), so CONCAT sits between
// comparison and shift.
//
// Prefix operators are not in the table (they have no left binding
// power); their operand binding powers are the public PREFIX_* constants.

/**
 * Answers the PHP 8 operator precedence for the Pratt loop: left and right
 * binding power and associativity of every infix and postfix operator, and
 * the operand powers of the prefix constructs.
 *
 * Preconditions: none; a token that is not an operator has binding power 0
 * and no associativity.
 *
 * Thread-safety: stateless; the table is a class constant.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $tighter = BindingPower::left(TokenKind::Plus) > BindingPower::left(TokenKind::Concat);
 *
 * References: ADR-001 §3.3; zend_language_parser.y; RFC "Change the
 * precedence of the concatenation operator". ARFA 1.3 P1: a pure function
 * of the token.
 *
 * @internal
 */
final class BindingPower
{
    // ── Operand binding powers for nud-only (prefix) constructs ──────────
    public const int LOWEST       = 0;    // a full expression: every operator binds
    public const int INCLUDE      = 0;    // include/require: lowest (T_INCLUDE)
    public const int PRINT        = 30;   // print: above and/or/xor (T_PRINT)
    public const int YIELD        = 40;   // yield / yield from (T_YIELD)
    public const int PREFIX_NOT   = 175;  // !  — between * and instanceof
    public const int PREFIX_UNARY = 195;  // ~ - + @ casts — above instanceof
    public const int PREFIX_CLONE = 210;  // clone — tightest (T_CLONE)

    /** ++ -- & take a variable (T_INC variable, '&' variable): only dereferences bind, not ** nor a postfix ++. */
    public const int PREFIX_VARIABLE = self::POSTFIX;

    /** left() of the dereferences ( [ -> ?-> ::, which bind tightest. */
    public const int DEREFERENCE = self::CALL;

    /** left() of every assignment operator: isAssignment($k) is left($k) === ASSIGNMENT. */
    public const int ASSIGNMENT = self::ASSIGN;

    private const int NONE    = 0;
    private const int LOW_OR  = 10;   // or
    private const int LOW_XOR = 20;   // xor
    private const int LOW_AND = 30;   // and
    private const int ASSIGN  = 50;   // = += … (right)
    private const int TERN    = 60;   // ?:     (non-assoc in PHP 8)
    private const int COAL    = 70;   // ??     (right)
    private const int OR_     = 80;   // ||
    private const int AND_    = 90;   // &&
    private const int BIT_OR  = 100;  // |
    private const int BIT_XOR = 110;  // ^
    private const int BIT_AND = 120;  // &
    private const int EQ      = 130;  // == != === !== <=> (non-assoc)
    private const int CMP     = 140;  // < <= > >=          (non-assoc)
    private const int PIPE    = 142;  // |>  (PHP 8.5, left)
    private const int CONCAT  = 145;  // .   (PHP ≥ 8.0)
    private const int SHIFT   = 150;  // << >>
    private const int ADD     = 160;  // + -
    private const int MUL     = 170;  // * / %
    private const int INST    = 180;  // instanceof (chains left: `$a instanceof B instanceof C`)
    private const int POWER   = 200;  // ** (right)
    private const int POSTFIX = 240;  // $a++ $a--
    private const int CALL    = 250;  // () [] -> ?-> ::

    /** Infix and postfix operators: left binding power and associativity. */
    private const array OPERATORS = [
        TokenKind::KwOr->name             => [self::LOW_OR, OperatorAssociativity::Left],
        TokenKind::KwXor->name            => [self::LOW_XOR, OperatorAssociativity::Left],
        TokenKind::KwAnd->name            => [self::LOW_AND, OperatorAssociativity::Left],

        TokenKind::Assign->name           => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::PlusAssign->name       => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::MinusAssign->name      => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::MulAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::DivAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::ModAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::PowAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::ConcatAssign->name     => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::AndAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::OrAssign->name         => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::XorAssign->name        => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::ShiftLeftAssign->name  => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::ShiftRightAssign->name => [self::ASSIGN, OperatorAssociativity::Right],
        TokenKind::CoalesceAssign->name   => [self::ASSIGN, OperatorAssociativity::Right],

        TokenKind::Question->name         => [self::TERN, OperatorAssociativity::None],
        TokenKind::Coalesce->name         => [self::COAL, OperatorAssociativity::Right],

        TokenKind::BoolOr->name           => [self::OR_, OperatorAssociativity::Left],
        TokenKind::BoolAnd->name          => [self::AND_, OperatorAssociativity::Left],

        TokenKind::Pipe->name             => [self::BIT_OR, OperatorAssociativity::Left],
        TokenKind::Caret->name            => [self::BIT_XOR, OperatorAssociativity::Left],
        TokenKind::Ampersand->name        => [self::BIT_AND, OperatorAssociativity::Left],

        TokenKind::Equal->name            => [self::EQ, OperatorAssociativity::None],
        TokenKind::Identical->name        => [self::EQ, OperatorAssociativity::None],
        TokenKind::NotEqual->name         => [self::EQ, OperatorAssociativity::None],
        TokenKind::NotIdentical->name     => [self::EQ, OperatorAssociativity::None],
        TokenKind::Spaceship->name        => [self::EQ, OperatorAssociativity::None],

        TokenKind::Less->name             => [self::CMP, OperatorAssociativity::None],
        TokenKind::LessEqual->name        => [self::CMP, OperatorAssociativity::None],
        TokenKind::Greater->name          => [self::CMP, OperatorAssociativity::None],
        TokenKind::GreaterEqual->name     => [self::CMP, OperatorAssociativity::None],

        TokenKind::PipeForward->name      => [self::PIPE, OperatorAssociativity::Left],
        TokenKind::Concat->name           => [self::CONCAT, OperatorAssociativity::Left],

        TokenKind::ShiftLeft->name        => [self::SHIFT, OperatorAssociativity::Left],
        TokenKind::ShiftRight->name       => [self::SHIFT, OperatorAssociativity::Left],

        TokenKind::Plus->name             => [self::ADD, OperatorAssociativity::Left],
        TokenKind::Minus->name            => [self::ADD, OperatorAssociativity::Left],

        TokenKind::Asterisk->name         => [self::MUL, OperatorAssociativity::Left],
        TokenKind::Slash->name            => [self::MUL, OperatorAssociativity::Left],
        TokenKind::Percent->name          => [self::MUL, OperatorAssociativity::Left],

        TokenKind::KwInstanceof->name     => [self::INST, OperatorAssociativity::Left],

        TokenKind::Power->name            => [self::POWER, OperatorAssociativity::Right],

        TokenKind::Increment->name        => [self::POSTFIX, OperatorAssociativity::Left],
        TokenKind::Decrement->name        => [self::POSTFIX, OperatorAssociativity::Left],

        TokenKind::LeftParen->name        => [self::CALL, OperatorAssociativity::Left],
        TokenKind::LeftBracket->name      => [self::CALL, OperatorAssociativity::Left],
        TokenKind::Arrow->name            => [self::CALL, OperatorAssociativity::Left],
        TokenKind::NullsafeArrow->name    => [self::CALL, OperatorAssociativity::Left],
        TokenKind::DoubleColon->name      => [self::CALL, OperatorAssociativity::Left],
    ];

    public static function left(TokenKind $kind): int
    {
        return self::OPERATORS[$kind->name][0] ?? self::NONE;
    }

    /**
     * The binding power of the right operand: equal to the left one for a
     * left-associative operator, one less for a right-associative one (so
     * the operator nests to the right), one more for a non-associative one
     * (so a second operator of the same level cannot follow).
     */
    public static function right(TokenKind $kind): int
    {
        $operator = self::OPERATORS[$kind->name] ?? null;

        if ($operator === null) {
            return self::NONE;
        }

        [$left, $associativity] = $operator;

        return match ($associativity) {
            OperatorAssociativity::Left  => $left,
            OperatorAssociativity::Right => $left - 1,
            OperatorAssociativity::None  => $left + 1,
        };
    }

    public static function associativity(TokenKind $kind): OperatorAssociativity
    {
        return self::OPERATORS[$kind->name][1] ?? OperatorAssociativity::None;
    }

    public static function isAssignment(TokenKind $kind): bool
    {
        return self::left($kind) === self::ASSIGN;
    }
}
