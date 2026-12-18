<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function shortOpenTagPreservesColumnAfterHtml(): void
    {
        $tokens = iterator_to_array((new PhpLexer())->tokens('prefix<? 1;'), false);
        self::assertSame(TokenKind::OpenTagShort, $tokens[1]->kind);
        self::assertSame(6, $tokens[1]->span->start->column);
        self::assertSame(8, $tokens[1]->span->end->column);
        self::assertSame(9, $tokens[2]->span->start->column);
    }

    #[Test]
    public function unsignedExponentAndStringLexemesPreserveExactSource(): void
    {
        $source = '<?php 1e42; 2e+3; 3e-4; "text";';
        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);
        self::assertSame(['1e42', '2e+3', '3e-4'], array_values(array_map(static fn(Token $token): string => $token->lexeme, array_filter($tokens, static fn(Token $token): bool => $token->kind === TokenKind::LiteralFloat))));
        foreach ($tokens as $token) {
            self::assertSame(substr($source, $token->span->start->offset, $token->span->end->offset - $token->span->start->offset), $token->lexeme);
        }
    }

    #[Test]
    public function longYieldTriviaRetainsCheckpointSpacing(): void
    {
        foreach ([str_repeat(' ', 3500), '//' . str_repeat('x', 3500) . "\n"] as $trivia) {
            $bag = new DiagnosticBag();
            $calls = 0;
            $limits = new ResourceLimits(cancellationProbe: static function () use (&$calls): bool {
                ++$calls;

                return false;
            });
            $tokens = iterator_to_array((new PhpLexer())->tokens('<?php yield' . $trivia . 'from $a;', $bag, new ResourceBudget($limits, $bag)), false);
            self::assertSame(TokenKind::KwYieldFrom, $tokens[1]->kind);
            self::assertSame(4, $calls);
            self::assertTrue($bag->isEmpty());
        }
    }
}
