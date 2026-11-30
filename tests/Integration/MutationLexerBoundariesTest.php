<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MutationLexerBoundariesTest extends TestCase
{
    /** @return iterable<string, array{string, TokenKind}> */
    public static function numbers(): iterable
    {
        foreach (['0x0', '0XfF', '0xA_B', '0o0', '0O7_1', '0b0', '0B1_0', '0', '1_000'] as $number) {
            yield $number => [$number, TokenKind::LiteralInteger];
        }
        foreach (['.5', '1.', '1.25', '1e2', '1E+2', '1e-2', '1_0.2_5'] as $number) {
            yield $number => [$number, TokenKind::LiteralFloat];
        }
    }

    #[DataProvider('numbers')]
    public function testNumericLexemesMatchNativeTokenizerAndDoNotConsumeDelimiters(string $number, TokenKind $kind): void
    {
        $source = '  ' . $number . ';$x';
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0), false);
        $native = token_get_all('<?php ' . $number . ';');
        self::assertIsArray($native[1]);
        self::assertSame($number, $native[1][1]);
        self::assertSame([$kind, TokenKind::Semicolon, TokenKind::Variable, TokenKind::Eof], array_map(static fn(Token $token): TokenKind => $token->kind, $tokens));
        self::assertSame($number, $tokens[0]->lexeme);
        self::assertSame(2, $tokens[0]->span->start->offset);
        self::assertSame(2 + strlen($number), $tokens[0]->span->end->offset);
        self::assertSame(';', $tokens[1]->lexeme);
        self::assertSame('$x', $tokens[2]->lexeme);
    }

    /** @return iterable<string, array{string, int, int, int}> */
    public static function offsets(): iterable
    {
        yield 'first line' => ['prefix $x;', 7, 1, 7];
        yield 'second line' => ["prefix\n  \$x;", 9, 2, 2];
        yield 'empty lines' => ["\n\n\$x;", 2, 3, 0];
        yield 'multibyte byte column' => ["é\né \$x;", 6, 2, 3];
    }

    #[DataProvider('offsets')]
    public function testFragmentPositionsAreRelativeToOriginalBytes(string $source, int $offset, int $line, int $column): void
    {
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, $offset), false);
        self::assertSame('$x', $tokens[0]->lexeme);
        self::assertSame([$line, $column, $offset], [$tokens[0]->span->start->line, $tokens[0]->span->start->column, $tokens[0]->span->start->offset]);
        self::assertSame($column + 2, $tokens[0]->span->end->column);
    }

    public function testAttributeAndMultilineCommentsPreserveFollowingPositions(): void
    {
        $source = "  #[A]\n/** a\nb */ \$x; #comment\n\$y;";
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0), false);
        self::assertSame(TokenKind::AttributeStart, $tokens[0]->kind);
        self::assertSame(2, $tokens[0]->span->start->column);
        self::assertSame(4, $tokens[0]->span->end->column);
        self::assertSame('$x', $tokens[3]->lexeme);
        self::assertSame(3, $tokens[3]->span->start->line);
        self::assertSame(5, $tokens[3]->span->start->column);
        self::assertSame('$y', $tokens[5]->lexeme);
        self::assertSame(4, $tokens[5]->span->start->line);
        self::assertSame(0, $tokens[5]->span->start->column);
    }

    public function testTerminalHashAndAttributeOpener(): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment('#', 0, $bag), false);
        self::assertCount(1, $tokens);
        self::assertSame(TokenKind::Eof, $tokens[0]->kind);
        self::assertTrue($bag->isEmpty());
        $tokens = iterator_to_array((new PhpLexer())->fragment('#[', 0), false);
        self::assertSame([TokenKind::AttributeStart, TokenKind::Eof], array_map(static fn(Token $token): TokenKind => $token->kind, $tokens));
    }

    public function testEscapedNewlineInStringUpdatesFollowingToken(): void
    {
        $source = '  "a' . "\\\n" . 'b";$x';
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0), false);
        self::assertSame(substr(string: $source, offset: 2, length: 6), $tokens[0]->lexeme);
        self::assertSame(2, $tokens[2]->span->start->line);
        self::assertSame(3, $tokens[2]->span->start->column);
    }
}
