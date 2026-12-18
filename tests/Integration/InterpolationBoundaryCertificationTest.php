<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\StringInterpolation;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InterpolationBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function literalScanningChecksBudgetAtChunkBoundaries(): void
    {
        $scanner = new StringInterpolation(new ExpressionParser());
        foreach ([1024 => 1, 1025 => 2, 2049 => 3] as $length => $expected) {
            $calls = 0;
            $bag = new DiagnosticBag();
            $limits = new ResourceLimits(cancellationProbe: static function () use (&$calls): bool {
                ++$calls;

                return false;
            });
            $budget = new ResourceBudget($limits, $bag);
            self::assertNull($scanner->parse(self::token('"' . str_repeat('a', $length) . '"'), $bag, $budget));
            self::assertSame($expected, $calls);
            self::assertTrue($bag->isEmpty());
        }
    }

    #[Test]
    public function unterminatedShellLiteralRetainsFinalByte(): void
    {
        $scanner = new StringInterpolation(new ExpressionParser());
        $node = $scanner->parse(self::token('`abc'), null);
        self::assertNotNull($node);
        self::assertSame(InterpolationKind::ShellExec, $node->interpolationKind());
        self::assertCount(1, $node->parts());
        $part = $node->parts()[0];
        self::assertInstanceOf(LiteralNode::class, $part);
        self::assertSame('abc', $part->value());
        self::assertSame(4, $part->span()->end->offset);
    }

    #[Test]
    public function unsupportedLiteralLayoutReturnsNull(): void
    {
        $scanner = new StringInterpolation(new ExpressionParser());
        self::assertNull($scanner->parse(self::token("'not interpolated'"), null));
    }

    private static function token(string $lexeme): Token
    {
        return new Token(TokenKind::LiteralString, $lexeme, new Span(new Position(1, 0, 0), new Position(1, strlen($lexeme), strlen($lexeme))));
    }
}
