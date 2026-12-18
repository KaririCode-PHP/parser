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

final class MutationLexerSpanContractsTest extends TestCase
{
    /** @return iterable<string, array{string, TokenKind}> */
    public static function numberCases(): iterable
    {
        foreach (['0', '19', '0x0', '0X9', '0xaB_CdEf', '0xF', '0o7', '0O0_17', '0b1', '0B0_101', '123_456'] as $number) {
            yield $number => [$number, TokenKind::LiteralInteger];
        }

        foreach (['.5', '1.', '1.2', '1e2', '1e+2', '1e-2', '1E0', '12_3.4_5E-6_7'] as $number) {
            yield $number => [$number, TokenKind::LiteralFloat];
        }
    }

    #[DataProvider('numberCases')]
    #[Test]
    public function numbersDoNotConsumeTheirFollowingToken(string $number, TokenKind $kind): void
    {
        $code = 'prefix; ' . $number . '; next';
        $tokens = self::fragment($code, 8);
        self::assertSame([$number, ';', 'next', ''], array_map(static fn(Token $t): string => $t->lexeme, $tokens));
        self::assertSame([$kind, TokenKind::Semicolon, TokenKind::Identifier, TokenKind::Eof], array_map(static fn(Token $t): TokenKind => $t->kind, $tokens));
        self::assertPositions($code, $tokens);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function commentCases(): iterable
    {
        yield 'hash' => ["a # comment\nb;", ['a', 'b', ';', '']];
        yield 'slash' => ["a // comment\nb;", ['a', 'b', ';', '']];
        yield 'empty line' => ["a //\nb;", ['a', 'b', ';', '']];
        yield 'block' => ["a /* comment */ b;", ['a', 'b', ';', '']];
        yield 'multiline block' => ["a /* x\n\n y */ b;", ['a', 'b', ';', '']];
        yield 'doc' => ["a /** docs\n */ b;", ['a', 'b', ';', '']];
        yield 'empty block' => ['a /**/ b;', ['a', 'b', ';', '']];
        yield 'attribute' => ['a #[B] b;', ['a', '#[', 'B', ']', 'b', ';', '']];
        yield 'attribute at end' => ['a #[', ['a', '#[', '']];
        yield 'hash at end' => ['a #', ['a', '']];
        yield 'slash at end' => ['a //', ['a', '']];
        yield 'public set' => ['a public(set)', ['a', 'public(set)', '']];
        yield 'private set' => ['a PRIVATE(set)', ['a', 'PRIVATE(set)', '']];
        yield 'protected set' => ['a protected(set)', ['a', 'protected(set)', '']];
    }

    /** @param list<string> $expected */
    #[DataProvider('commentCases')]
    #[Test]
    public function commentsAttributesAndCompoundTokensKeepAbsoluteSpans(string $code, array $expected): void
    {
        $tokens = self::fragment($code);
        self::assertSame($expected, array_map(static fn(Token $t): string => $t->lexeme, $tokens));
        self::assertPositions($code, $tokens);
    }

    #[Test]
    public function fragmentPositionsAtFirstLineAndAfterConsecutiveNewlines(): void
    {
        $code = "abc;\n\n  foo;\n  bar;";
        foreach ([0, 2, 5, 6, 8, 15] as $offset) {
            $tokens = self::fragment($code, $offset);
            self::assertPositions($code, $tokens);
            self::assertGreaterThanOrEqual($offset, $tokens[0]->span->start->offset);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function nestedLiterals(): iterable
    {
        yield 'heredoc in a string' => ["\$s = \"{\$a(<<<B\nx \$y\nB)}\" . 'z';"];
        yield 'indented heredoc in a string' => ["\$s = \"{\$a(<<<B\n  x\n  B)}\";\n\$t;"];
        yield 'nowdoc in a string' => ["\$s = \"{\$a(<<<'B'\nx {\$y\nB)}\";"];
        yield 'escaped line break in a heredoc in a string' => ["\$s = \"{\$a(<<<B\nx\\\nB)}\";"];
        yield 'unterminated heredoc in a string' => ["\$s = \"{\$a(<<<B\nab{\$c} xyz"];
        yield 'data after __halt_compiler' => ["f();\n__halt_compiler();\ndata\n<?php x"];
        yield 'data after a close tag' => ["__halt_compiler() ?>\nPK\n x"];
    }

    #[DataProvider('nestedLiterals')]
    #[Test]
    public function nestedLiteralsAndHaltedDataKeepAbsoluteSpans(string $code): void
    {
        self::assertPositions($code, self::fragment($code));
    }

    /** @return iterable<string, array{string}> */
    public static function unterminatedComments(): iterable
    {
        yield 'single line' => ['a; /* comment'];
        yield 'multiple lines' => ["a;\n/* comment\nlast"];
        yield 'terminal newline' => ["a;\n/* comment\n"];
        yield 'empty tail' => ['a; /*'];
    }

    #[DataProvider('unterminatedComments')]
    #[Test]
    public function unterminatedCommentEndsAtRealEof(string $code): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment(code: $code, offset: 0, bag: $bag), false);
        self::assertCount(1, $bag->errors());
        self::assertPosition($code, $bag->errors()[0]->span->end);
        self::assertSame(TokenKind::Eof, $tokens[count($tokens) - 1]->kind);
        self::assertPositions($code, $tokens);
    }

    /** @return list<Token> */
    private static function fragment(string $code, int $offset = 0): array
    {
        return iterator_to_array((new PhpLexer())->fragment($code, $offset), false);
    }

    /** @param list<Token> $tokens */
    private static function assertPositions(string $source, array $tokens): void
    {
        foreach ($tokens as $token) {
            $start = $token->span->start;
            $end = $token->span->end;
            self::assertSame($token->lexeme, substr(string: $source, offset: $start->offset, length: $end->offset - $start->offset));
            self::assertPosition($source, $start);
            self::assertPosition($source, $end);
        }
    }

    private static function assertPosition(string $source, Position $position): void
    {
        $prefix = substr(string: $source, offset: 0, length: $position->offset);
        $newline = strrpos($prefix, "\n");
        self::assertSame(1 + substr_count($prefix, "\n"), $position->line);
        self::assertSame($newline === false ? strlen($prefix) : strlen($prefix) - $newline - 1, $position->column);
    }
}
