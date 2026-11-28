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
// (tests/Conformance/PrecedenceConformanceTest).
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
 */
final class BindingPower
{
    // ── Operand binding powers for nud-only (prefix) constructs ──────────
    public const int INCLUDE      = 0;    // include/require: lowest (T_INCLUDE)
    public const int PRINT        = 30;   // print: above and/or/xor (T_PRINT)
    public const int YIELD        = 40;   // yield / yield from (T_YIELD)
    public const int PREFIX_NOT   = 175;  // !  — between * and instanceof
    public const int PREFIX_UNARY = 195;  // ~ - + @ casts ++ -- — above instanceof
    public const int PREFIX_CLONE = 210;  // clone — tightest (T_CLONE)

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
    private const int CONCAT  = 145;  // .   (PHP ≥ 8.0)
    private const int SHIFT   = 150;  // << >>
    private const int ADD     = 160;  // + -
    private const int MUL     = 170;  // * / %
    private const int INST    = 180;  // instanceof (chains left: `$a instanceof B instanceof C`)
    private const int POWER   = 200;  // ** (right)
    private const int POSTFIX = 240;  // $a++ $a--
    private const int CALL    = 250;  // () [] -> ?-> ::

    /** @var array<string, array{lbp: int, rbp: int, assoc: OperatorAssociativity}> */
    private static array $table = [];

    private static bool $built = false;

    public static function left(TokenKind $kind): int
    {
        if (!self::$built) {
            self::build();
        }

        return self::$table[$kind->name]['lbp'] ?? self::NONE;
    }

    public static function right(TokenKind $kind): int
    {
        if (!self::$built) {
            self::build();
        }

        return self::$table[$kind->name]['rbp'] ?? self::NONE;
    }

    public static function associativity(TokenKind $kind): OperatorAssociativity
    {
        if (!self::$built) {
            self::build();
        }

        return self::$table[$kind->name]['assoc'] ?? OperatorAssociativity::None;
    }

    public static function isAssignment(TokenKind $kind): bool
    {
        return self::left($kind) === self::ASSIGN;
    }

    private static function build(): void
    {
        self::$built = true;

        $l = static fn(int $bp): array => ['lbp' => $bp, 'rbp' => $bp, 'assoc' => OperatorAssociativity::Left];
        $r = static fn(int $bp): array => ['lbp' => $bp, 'rbp' => $bp - 1, 'assoc' => OperatorAssociativity::Right];
        $n = static fn(int $bp): array => ['lbp' => $bp, 'rbp' => $bp + 1, 'assoc' => OperatorAssociativity::None];

        self::$table = [
            TokenKind::KwOr->name  => $l(self::LOW_OR),
            TokenKind::KwXor->name => $l(self::LOW_XOR),
            TokenKind::KwAnd->name => $l(self::LOW_AND),

            TokenKind::Assign->name           => $r(self::ASSIGN),
            TokenKind::PlusAssign->name       => $r(self::ASSIGN),
            TokenKind::MinusAssign->name      => $r(self::ASSIGN),
            TokenKind::MulAssign->name        => $r(self::ASSIGN),
            TokenKind::DivAssign->name        => $r(self::ASSIGN),
            TokenKind::ModAssign->name        => $r(self::ASSIGN),
            TokenKind::PowAssign->name        => $r(self::ASSIGN),
            TokenKind::ConcatAssign->name     => $r(self::ASSIGN),
            TokenKind::AndAssign->name        => $r(self::ASSIGN),
            TokenKind::OrAssign->name         => $r(self::ASSIGN),
            TokenKind::XorAssign->name        => $r(self::ASSIGN),
            TokenKind::ShiftLeftAssign->name  => $r(self::ASSIGN),
            TokenKind::ShiftRightAssign->name => $r(self::ASSIGN),
            TokenKind::CoalesceAssign->name   => $r(self::ASSIGN),

            TokenKind::Question->name => $n(self::TERN),
            TokenKind::Coalesce->name => $r(self::COAL),

            TokenKind::BoolOr->name  => $l(self::OR_),
            TokenKind::BoolAnd->name => $l(self::AND_),

            TokenKind::Pipe->name      => $l(self::BIT_OR),
            TokenKind::Caret->name     => $l(self::BIT_XOR),
            TokenKind::Ampersand->name => $l(self::BIT_AND),

            TokenKind::Equal->name        => $n(self::EQ),
            TokenKind::Identical->name    => $n(self::EQ),
            TokenKind::NotEqual->name     => $n(self::EQ),
            TokenKind::NotIdentical->name => $n(self::EQ),
            TokenKind::Spaceship->name    => $n(self::EQ),

            TokenKind::Less->name         => $n(self::CMP),
            TokenKind::LessEqual->name    => $n(self::CMP),
            TokenKind::Greater->name      => $n(self::CMP),
            TokenKind::GreaterEqual->name => $n(self::CMP),

            TokenKind::Concat->name => $l(self::CONCAT),

            TokenKind::ShiftLeft->name  => $l(self::SHIFT),
            TokenKind::ShiftRight->name => $l(self::SHIFT),

            TokenKind::Plus->name  => $l(self::ADD),
            TokenKind::Minus->name => $l(self::ADD),

            TokenKind::Asterisk->name => $l(self::MUL),
            TokenKind::Slash->name    => $l(self::MUL),
            TokenKind::Percent->name  => $l(self::MUL),

            TokenKind::KwInstanceof->name => $l(self::INST),

            TokenKind::Power->name => $r(self::POWER),

            TokenKind::Increment->name => $l(self::POSTFIX),
            TokenKind::Decrement->name => $l(self::POSTFIX),

            TokenKind::LeftParen->name     => $l(self::CALL),
            TokenKind::LeftBracket->name   => $l(self::CALL),
            TokenKind::Arrow->name         => $l(self::CALL),
            TokenKind::NullsafeArrow->name => $l(self::CALL),
            TokenKind::DoubleColon->name   => $l(self::CALL),
        ];
    }
}
