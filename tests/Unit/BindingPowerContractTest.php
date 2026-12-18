<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\OperatorAssociativity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\BindingPower;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BindingPowerContractTest extends TestCase
{
    #[Test]
    public function operatorLevelsAndAssociativityAreConsistent(): void
    {
        $previous = 0;

        foreach (self::levels() as [$associativity, $operators]) {
            $power = BindingPower::left($operators[0]);
            self::assertGreaterThan($previous, $power);

            foreach ($operators as $operator) {
                self::assertSame($power, BindingPower::left($operator), $operator->name);
                self::assertSame($associativity, BindingPower::associativity($operator), $operator->name);
                $right = match ($associativity) {
                    OperatorAssociativity::Left => $power,
                    OperatorAssociativity::Right => $power - 1,
                    OperatorAssociativity::None => $power + 1,
                };
                self::assertSame($right, BindingPower::right($operator), $operator->name);
                self::assertSame(in_array($operator, self::assignments(), true), BindingPower::isAssignment($operator));
            }

            $previous = $power;
        }
    }

    #[Test]
    public function nonOperatorsHaveNoBindingPowerOrAssociativity(): void
    {
        $operators = [];
        foreach (self::levels() as [, $level]) {
            $operators = [...$operators, ...$level];
        }

        foreach (TokenKind::cases() as $kind) {
            if (in_array($kind, $operators, true)) {
                continue;
            }

            self::assertSame(0, BindingPower::left($kind), $kind->name);
            self::assertSame(0, BindingPower::right($kind), $kind->name);
            self::assertSame(OperatorAssociativity::None, BindingPower::associativity($kind), $kind->name);
            self::assertFalse(BindingPower::isAssignment($kind), $kind->name);
        }
    }

    /** @return list<array{OperatorAssociativity, non-empty-list<TokenKind>}> */
    private static function levels(): array
    {
        $left = OperatorAssociativity::Left;
        $right = OperatorAssociativity::Right;
        $none = OperatorAssociativity::None;

        return [
            [$left, [TokenKind::KwOr]],
            [$left, [TokenKind::KwXor]],
            [$left, [TokenKind::KwAnd]],
            [$right, self::assignments()],
            [$none, [TokenKind::Question]],
            [$right, [TokenKind::Coalesce]],
            [$left, [TokenKind::BoolOr]],
            [$left, [TokenKind::BoolAnd]],
            [$left, [TokenKind::Pipe]],
            [$left, [TokenKind::Caret]],
            [$left, [TokenKind::Ampersand]],
            [$none, [TokenKind::Equal, TokenKind::Identical, TokenKind::NotEqual, TokenKind::NotIdentical, TokenKind::Spaceship]],
            [$none, [TokenKind::Less, TokenKind::LessEqual, TokenKind::Greater, TokenKind::GreaterEqual]],
            [$left, [TokenKind::PipeForward]],
            [$left, [TokenKind::Concat]],
            [$left, [TokenKind::ShiftLeft, TokenKind::ShiftRight]],
            [$left, [TokenKind::Plus, TokenKind::Minus]],
            [$left, [TokenKind::Asterisk, TokenKind::Slash, TokenKind::Percent]],
            [$left, [TokenKind::KwInstanceof]],
            [$right, [TokenKind::Power]],
            [$left, [TokenKind::Increment, TokenKind::Decrement]],
            [$left, [TokenKind::LeftParen, TokenKind::LeftBracket, TokenKind::Arrow, TokenKind::NullsafeArrow, TokenKind::DoubleColon]],
        ];
    }

    /** @return non-empty-list<TokenKind> */
    private static function assignments(): array
    {
        return [
            TokenKind::Assign, TokenKind::PlusAssign, TokenKind::MinusAssign, TokenKind::MulAssign,
            TokenKind::DivAssign, TokenKind::ModAssign, TokenKind::PowAssign, TokenKind::ConcatAssign,
            TokenKind::AndAssign, TokenKind::OrAssign, TokenKind::XorAssign, TokenKind::ShiftLeftAssign,
            TokenKind::ShiftRightAssign, TokenKind::CoalesceAssign,
        ];
    }
}
