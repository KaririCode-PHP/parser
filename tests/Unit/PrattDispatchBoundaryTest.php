<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\CastNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\BindingPower;
use KaririCode\Parser\Core\Parser\StatementContext;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrattDispatchBoundaryTest extends TestCase
{
    #[Test]
    public function everyNamePrefixRetainsItsLexeme(): void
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

    #[Test]
    public function everyTerminatorIsLeftForTheEnclosingGrammar(): void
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

    #[Test]
    public function everyNonOperatorTerminatesEvenAtMinimumIntegerThreshold(): void
    {
        foreach (TokenKind::cases() as $kind) {
            if (BindingPower::left($kind) !== 0) {
                continue;
            }

            foreach ([PHP_INT_MIN, -1, 0] as $threshold) {
                $bag = new DiagnosticBag();
                $cursor = TokenCursor::fromTokens([
                    new Token(TokenKind::Identifier, 'f', Span::zero()),
                    new Token($kind, '', Span::zero()),
                ], $bag);

                self::assertInstanceOf(NameNode::class, (new ExpressionParser())->parse($cursor, $threshold));
                self::assertSame(1, $cursor->position(), $kind->name);
                self::assertTrue($bag->isEmpty());
            }
        }
    }

    #[Test]
    public function negativeThresholdStillConsumesInfixOperators(): void
    {
        foreach ([PHP_INT_MIN, -1, 0] as $threshold) {
            $bag = new DiagnosticBag();
            $cursor = TokenCursor::fromTokens([
                new Token(TokenKind::LiteralInteger, '1', Span::zero()),
                new Token(TokenKind::Plus, '+', Span::zero()),
                new Token(TokenKind::LiteralInteger, '2', Span::zero()),
                new Token(TokenKind::Semicolon, ';', Span::zero()),
            ], $bag);

            self::assertInstanceOf(\KaririCode\Parser\Core\AST\Expr\BinaryNode::class, (new ExpressionParser())->parse($cursor, $threshold));
            self::assertSame(3, $cursor->position());
            self::assertTrue($bag->isEmpty());
        }
    }

    #[Test]
    public function anAnonymousClassModifierNeedsNoBag(): void
    {
        // The modifier Zend refuses has no bag to go to: the class is parsed all the same.
        $context = new class implements StatementContext {
            public function parseBlockStatement(TokenCursor $cursor): Node
            {
                throw new \LogicException('No block in this source');
            }

            public function parseParameterList(TokenCursor $cursor): array
            {
                return [];
            }

            public function parseTypeDeclaration(TokenCursor $cursor): Node
            {
                throw new \LogicException('No type in this source');
            }

            public function parseAttributeGroups(TokenCursor $cursor): array
            {
                return [];
            }

            public function parseClassBody(TokenCursor $cursor): array
            {
                $cursor->expectKind(TokenKind::LeftBrace);
                $cursor->expectKind(TokenKind::RightBrace);

                return [];
            }
        };
        $cursor = TokenCursor::fromTokens([
            new Token(TokenKind::KwNew, 'new', Span::zero()), new Token(TokenKind::KwFinal, 'final', Span::zero()),
            new Token(TokenKind::KwClass, 'class', Span::zero()), new Token(TokenKind::LeftBrace, '{', Span::zero()),
            new Token(TokenKind::RightBrace, '}', Span::zero()),
        ], null);

        self::assertInstanceOf(NewNode::class, (new ExpressionParser($context))->parse($cursor));
        self::assertSame(5, $cursor->position());
    }

    #[Test]
    public function aWriteProblemNeedsNoBag(): void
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

    #[Test]
    public function everyCastPrefixRetainsItsOperator(): void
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
