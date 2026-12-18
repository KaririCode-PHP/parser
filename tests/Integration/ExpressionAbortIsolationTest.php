<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\ResourceExhausted;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExpressionAbortIsolationTest extends TestCase
{
    #[Test]
    public function arrayNestingIsRestoredAfterResourceAbort(): void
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

    #[Test]
    public function nestingDepthIsRestoredAfterResourceAbort(): void
    {
        $parser = new ExpressionParser();
        $bag = new DiagnosticBag();
        $aborted = false;
        try {
            $parser->parse(TokenCursor::fromTokens(self::nested(700), $bag, new ResourceBudget(new ResourceLimits(maxRecursionDepth: 600), $bag)));
        } catch (ResourceExhausted) {
            $aborted = true;
        }
        self::assertTrue($aborted);

        // One level per parenthesis: left over, the 600 levels of the abort
        // and these 500 would pass ErrorRecovery::MAX_DEPTH (1024).
        $next = new DiagnosticBag();
        $parser->parse(TokenCursor::fromTokens(self::nested(500), $next));
        self::assertSame([], $next->errors());
    }

    /** @return list<Token> `((…(1)…))` with $depth parentheses */
    private static function nested(int $depth): array
    {
        return [
            ...array_fill(0, $depth, self::token(TokenKind::LeftParen, '(')),
            self::token(TokenKind::LiteralInteger, '1'),
            ...array_fill(0, $depth, self::token(TokenKind::RightParen, ')')),
        ];
    }

    private static function token(TokenKind $kind, string $lexeme): Token
    {
        return new Token($kind, $lexeme, Span::zero());
    }
}
