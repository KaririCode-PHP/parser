<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefectLexerOracleTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function whitespace(): iterable
    {
        yield 'space' => [' '];
        yield 'tab' => ["\t"];
        yield 'CR' => ["\r"];
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
    }

    #[DataProvider('whitespace')]
    #[Test]
    public function eachWhitespaceConditionIndependentlyPreservesTokens(string $separator): void
    {
        $source = '$x' . $separator . ';' . $separator . '$y';
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0, $bag), false);
        self::assertSame([TokenKind::Variable, TokenKind::Semicolon, TokenKind::Variable, TokenKind::Eof], array_map(static fn(Token $t): TokenKind => $t->kind, $tokens));
        self::assertSame(['$x', ';', '$y', ''], array_map(static fn(Token $t): string => $t->lexeme, $tokens));
        self::assertSame(2 + strlen($separator), $tokens[1]->span->start->offset);
        self::assertSame(3 + 2 * strlen($separator), $tokens[2]->span->start->offset);
        self::assertTrue($bag->isEmpty());
        self::assertPositions($source, $tokens);
    }

    /** @return iterable<string, array{string, TokenKind}> */
    public static function yieldCases(): iterable
    {
        yield 'ordinary' => ['yield from $x;', TokenKind::KwYieldFrom];
        yield 'upper case' => ['YIELD FROM $x;', TokenKind::KwYieldFrom];
        yield 'mixed case' => ['YiElD fRoM $x;', TokenKind::KwYieldFrom];
        yield 'multiple spaces' => ['yield  from $x;', TokenKind::KwYieldFrom];
        yield 'tab' => ["yield\tfrom \$x;", TokenKind::KwYieldFrom];
        yield 'LF' => ["yield\nfrom \$x;", TokenKind::KwYieldFrom];
        yield 'CRLF' => ["yield\r\nfrom \$x;", TokenKind::KwYieldFrom];
        yield 'block comment' => ['yield/**/from $x;', TokenKind::KwYieldFrom];
        yield 'multiline block comment' => ["yield /* a\nb */ FROM \$x;", TokenKind::KwYieldFrom];
        yield 'line comment' => ["yield//comment\nfrom \$x;", TokenKind::KwYieldFrom];
        yield 'hash comment' => ["yield#comment\r\nfrom \$x;", TokenKind::KwYieldFrom];
        yield 'CR comment' => ["yield//comment\rfrom \$x;", TokenKind::KwYieldFrom];
        yield 'comment contains close tag' => ["yield //?>\nfrom \$x;", TokenKind::KwYieldFrom];
        yield 'qualified operand' => ['yield from \Foo;', TokenKind::KwYieldFrom];
        yield 'terminal' => ['yield from', TokenKind::KwYieldFrom];
        yield 'identifier suffix' => ['yield fromage;', TokenKind::KwYield];
        yield 'numeric suffix' => ['yield from9;', TokenKind::KwYield];
        yield 'underscore suffix' => ['yield from_foo;', TokenKind::KwYield];
        yield 'non ASCII suffix' => ['yield fromé;', TokenKind::KwYield];
        yield 'comment then near miss' => ["yield /* a\nb */ FROMAGE;", TokenKind::KwYield];
        yield 'attribute is not trivia' => ['yield#[A]from;', TokenKind::KwYield];
        yield 'ordinary yield' => ['yield $x;', TokenKind::KwYield];
        yield 'terminal yield' => ['yield', TokenKind::KwYield];
    }

    #[DataProvider('yieldCases')]
    #[Test]
    public function yieldFromMatchesNativeTokenizerAndRawSpans(string $source, TokenKind $expected): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0, $bag), false);
        self::assertSame($expected, $tokens[0]->kind);
        $native = [];
        foreach (token_get_all('<?php ' . $source) as $token) {
            if (is_string($token)) {
                $native[] = $token;
            } elseif (!in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $native[] = $token[1];
            }
        }

        self::assertSame([...$native, ''], array_map(static fn(Token $t): string => $t->lexeme, $tokens));
        self::assertTrue($bag->isEmpty());
        self::assertPositions($source, $tokens);
    }

    /** @return iterable<string, array{string, list<TokenKind>}> */
    public static function tagCases(): iterable
    {
        yield 'empty' => ['', [TokenKind::Eof]];
        yield 'short tag at EOF' => ['<?', [TokenKind::OpenTagShort, TokenKind::Eof]];
        yield 'echo tag at EOF' => ['<?=', [TokenKind::OpenTagWithEcho, TokenKind::Eof]];
        yield 'long tag at EOF' => ['<?PHP', [TokenKind::OpenTag, TokenKind::Eof]];
        yield 'prefixed short tag' => ["html\n<?", [TokenKind::InlineHtml, TokenKind::OpenTagShort, TokenKind::Eof]];
    }

    /** @param list<TokenKind> $expected */
    #[DataProvider('tagCases')]
    #[Test]
    public function tagBoundariesDoNotConsumePastInput(string $source, array $expected): void
    {
        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);
        self::assertSame($expected, array_map(static fn(Token $t): TokenKind => $t->kind, $tokens));
        self::assertPositions($source, $tokens);
    }

    /** @param list<Token> $tokens */
    private static function assertPositions(string $source, array $tokens): void
    {
        foreach ($tokens as $token) {
            self::assertSame($token->lexeme, substr($source, $token->span->start->offset, $token->span->end->offset - $token->span->start->offset));
            self::assertPosition($source, $token->span->start);
            self::assertPosition($source, $token->span->end);
            if ($token->kind === TokenKind::Eof) {
                self::assertSame(strlen($source), $token->span->start->offset);
            }
        }
    }

    private static function assertPosition(string $source, Position $position): void
    {
        self::assertGreaterThanOrEqual(0, $position->offset);
        self::assertLessThanOrEqual(strlen($source), $position->offset);
        $before = substr($source, 0, $position->offset);
        $last = strrpos($before, "\n");
        self::assertSame(1 + substr_count($before, "\n"), $position->line);
        self::assertSame($last === false ? strlen($before) : strlen($before) - $last - 1, $position->column);
    }
}
