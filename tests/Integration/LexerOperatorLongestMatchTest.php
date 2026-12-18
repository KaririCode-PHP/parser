<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerOperatorLongestMatchTest extends TestCase
{
    #[Test]
    public function everyCompoundOperatorWithSuffixAndAtEof(): void
    {
        $operators = [
            '===' => TokenKind::Identical,
            '!==' => TokenKind::NotIdentical,
            '<=>' => TokenKind::Spaceship,
            '**=' => TokenKind::PowAssign,
            '<<=' => TokenKind::ShiftLeftAssign,
            '>>=' => TokenKind::ShiftRightAssign,
            '??=' => TokenKind::CoalesceAssign,
            '...' => TokenKind::Ellipsis,
            '?->' => TokenKind::NullsafeArrow,
            '==' => TokenKind::Equal,
            '!=' => TokenKind::NotEqual,
            '<>' => TokenKind::NotEqual,
            '<=' => TokenKind::LessEqual,
            '>=' => TokenKind::GreaterEqual,
            '+=' => TokenKind::PlusAssign,
            '-=' => TokenKind::MinusAssign,
            '*=' => TokenKind::MulAssign,
            '/=' => TokenKind::DivAssign,
            '%=' => TokenKind::ModAssign,
            '.=' => TokenKind::ConcatAssign,
            '&=' => TokenKind::AndAssign,
            '|=' => TokenKind::OrAssign,
            '|>' => TokenKind::PipeForward,
            '^=' => TokenKind::XorAssign,
            '**' => TokenKind::Power,
            '<<' => TokenKind::ShiftLeft,
            '>>' => TokenKind::ShiftRight,
            '&&' => TokenKind::BoolAnd,
            '||' => TokenKind::BoolOr,
            '??' => TokenKind::Coalesce,
            '++' => TokenKind::Increment,
            '--' => TokenKind::Decrement,
            '->' => TokenKind::Arrow,
            '=>' => TokenKind::DoubleArrow,
            '::' => TokenKind::DoubleColon,
        ];
        foreach ($operators as $lexeme => $kind) {
            foreach (['', ';', '$x'] as $suffix) {
                $tokens = iterator_to_array((new PhpLexer())->tokens('<?php ' . $lexeme . $suffix), false);
                self::assertSame($kind, $tokens[1]->kind, $lexeme);
                self::assertSame($lexeme, $tokens[1]->lexeme);
                self::assertSame(6, $tokens[1]->span->start->offset);
                self::assertSame(6 + strlen($lexeme), $tokens[1]->span->end->offset);
            }
        }
    }

    #[Test]
    public function ambiguousPrefixesAndSpecialLexicalContexts(): void
    {
        foreach ([
            ['====', [TokenKind::Identical, TokenKind::Assign]],
            ['!==!', [TokenKind::NotIdentical, TokenKind::BoolNot]],
            ['??==', [TokenKind::CoalesceAssign, TokenKind::Assign]],
            ['....', [TokenKind::Ellipsis, TokenKind::Concat]],
            ['?->>', [TokenKind::NullsafeArrow, TokenKind::Greater]],
            ['.5', [TokenKind::LiteralFloat]],
            ['#[', [TokenKind::AttributeStart]],
            ['(int)', [TokenKind::CastInt]],
        ] as [$body, $expected]) {
            $tokens = iterator_to_array((new PhpLexer())->tokens('<?php ' . $body), false);
            self::assertSame($expected, array_map(static fn(Token $token): TokenKind => $token->kind, array_slice($tokens, 1, -1)), $body);
        }
    }
}
