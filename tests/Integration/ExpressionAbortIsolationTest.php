<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Parser\ResourceExhausted;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\TestCase;

final class ExpressionAbortIsolationTest extends TestCase
{
    public function testArrayNestingIsRestoredAfterResourceAbort(): void
    {
        $parser = new ExpressionParser();
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(maxRecursionDepth: 1), $bag);
        $cursor = TokenCursor::fromTokens([
            self::token(TokenKind::LeftBracket, '['),
            self::token(TokenKind::LiteralInteger, '1'),
            self::token(TokenKind::RightBracket, ']'),
        ], $bag, $budget);
        $aborted = false;
        try {
            $parser->parse($cursor);
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);
        self::assertCount(1, $bag->errors());
        self::assertSame(DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, $bag->errors()[0]->code);

        $invalid = new DiagnosticBag();
        $result = $parser->parse(TokenCursor::fromTokens([
            self::token(TokenKind::LeftBracket, '['),
            self::token(TokenKind::Comma, ','),
            self::token(TokenKind::Variable, '$value'),
            self::token(TokenKind::RightBracket, ']'),
        ], $invalid));
        self::assertInstanceOf(ArrayLiteralNode::class, $result);
        self::assertCount(1, $invalid->errors());
        self::assertSame(DiagnosticCode::EMPTY_ARRAY_ELEMENT, $invalid->errors()[0]->code);
        self::assertCount(1, $bag->errors());
    }

    private static function token(TokenKind $kind, string $lexeme): Token
    {
        return new Token($kind, $lexeme, Span::zero());
    }
}
