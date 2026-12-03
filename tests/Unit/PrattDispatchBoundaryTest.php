<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\AST\ErrorNode;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Expr\CastNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\UnaryNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\TestCase;

final class PrattDispatchBoundaryTest extends TestCase
{
    public function testEveryNamePrefixRetainsItsLexeme(): void
    {
        foreach ([
            [TokenKind::Identifier, 'f'], [TokenKind::QualifiedName, 'A\b'],
            [TokenKind::FullyQualifiedName, '\A\b'], [TokenKind::RelativeName, 'namespace\b'],
            [TokenKind::KwSelf, 'self'], [TokenKind::KwParent, 'parent'],
            [TokenKind::KwBool, 'bool'], [TokenKind::KwInt, 'int'],
            [TokenKind::KwFloat, 'float'], [TokenKind::KwString, 'string'],
            [TokenKind::KwVoid, 'void'], [TokenKind::KwNever, 'never'],
            [TokenKind::KwMixed, 'mixed'], [TokenKind::KwIterable, 'iterable'],
            [TokenKind::KwObject, 'object'], [TokenKind::KwEnum, 'enum'],
            [TokenKind::KwReadonly, 'readonly'],
        ] as [$kind, $lexeme]) {
            $bag = new DiagnosticBag();
            $cursor = TokenCursor::fromTokens([new Token($kind, $lexeme, Span::zero())], $bag);
            $node = (new ExpressionParser())->parse($cursor);
            self::assertInstanceOf(NameNode::class, $node);
            self::assertSame($lexeme, $node->name());
            self::assertSame(1, $cursor->position());
            self::assertTrue($bag->isEmpty());
        }
    }

    public function testEveryTerminatorIsLeftForTheEnclosingGrammar(): void
    {
        foreach ([
            TokenKind::Semicolon, TokenKind::Comma, TokenKind::RightParen, TokenKind::RightBracket,
            TokenKind::RightBrace, TokenKind::DoubleArrow, TokenKind::Colon, TokenKind::Eof,
            TokenKind::CloseTag, TokenKind::KwAs,
        ] as $kind) {
            $bag = new DiagnosticBag();
            $cursor = TokenCursor::fromTokens([new Token($kind, '', Span::zero())], $bag);
            self::assertInstanceOf(ErrorNode::class, (new ExpressionParser())->parse($cursor));
            self::assertSame(0, $cursor->position(), $kind->name);
            self::assertCount(1, $bag->errors());
        }
    }

    public function testAWriteProblemNeedsNoBag(): void
    {
        $cursor = TokenCursor::fromTokens([
            new Token(TokenKind::Identifier, 'f', Span::zero()), new Token(TokenKind::LeftParen, '(', Span::zero()),
            new Token(TokenKind::RightParen, ')', Span::zero()), new Token(TokenKind::Assign, '=', Span::zero()),
            new Token(TokenKind::LiteralInteger, '1', Span::zero()),
        ], null);

        self::assertInstanceOf(AssignNode::class, (new ExpressionParser())->parse($cursor), "f() = 1, Can't use function return value in write context");
        self::assertSame(5, $cursor->position());

        $cursor = TokenCursor::fromTokens([
            new Token(TokenKind::Identifier, 'f', Span::zero()), new Token(TokenKind::LeftParen, '(', Span::zero()),
            new Token(TokenKind::RightParen, ')', Span::zero()), new Token(TokenKind::Increment, '++', Span::zero()),
        ], null);

        self::assertInstanceOf(UnaryNode::class, (new ExpressionParser())->parse($cursor), "f()++, Can't use function return value in write context");
        self::assertSame(4, $cursor->position());
    }

    public function testEveryCastPrefixRetainsItsOperator(): void
    {
        foreach ([TokenKind::CastInt, TokenKind::CastFloat, TokenKind::CastString, TokenKind::CastBool, TokenKind::CastArray, TokenKind::CastObject, TokenKind::CastUnset] as $kind) {
            $bag = new DiagnosticBag();
            $cursor = TokenCursor::fromTokens([new Token($kind, '(cast)', Span::zero()), new Token(TokenKind::LiteralInteger, '1', Span::zero())], $bag);
            $node = (new ExpressionParser())->parse($cursor);
            self::assertInstanceOf(CastNode::class, $node);
            self::assertSame($kind, $node->castKind());
            self::assertSame(2, $cursor->position());
            self::assertSame($kind === TokenKind::CastUnset ? ['The (unset) cast is no longer supported'] : [], \array_map(static fn($d): string => $d->message, $bag->all()));
        }
    }
}
