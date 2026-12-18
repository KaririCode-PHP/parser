<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
    #[Test]
    public function numericLexemesMatchNativeTokenizerAndDoNotConsumeDelimiters(string $number, TokenKind $kind): void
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
    #[Test]
    public function fragmentPositionsAreRelativeToOriginalBytes(string $source, int $offset, int $line, int $column): void
    {
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, $offset), false);
        self::assertSame('$x', $tokens[0]->lexeme);
        self::assertSame([$line, $column, $offset], [$tokens[0]->span->start->line, $tokens[0]->span->start->column, $tokens[0]->span->start->offset]);
        self::assertSame($column + 2, $tokens[0]->span->end->column);
    }

    #[Test]
    public function attributeAndMultilineCommentsPreserveFollowingPositions(): void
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

    #[Test]
    public function terminalHashAndAttributeOpener(): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment('#', 0, $bag), false);
        self::assertCount(1, $tokens);
        self::assertSame(TokenKind::Eof, $tokens[0]->kind);
        self::assertTrue($bag->isEmpty());
        $tokens = iterator_to_array((new PhpLexer())->fragment('#[', 0), false);
        self::assertSame([TokenKind::AttributeStart, TokenKind::Eof], array_map(static fn(Token $token): TokenKind => $token->kind, $tokens));
    }

    #[Test]
    public function escapedNewlineInStringUpdatesFollowingToken(): void
    {
        $source = '  "a' . "\\\n" . 'b";$x';
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0), false);
        self::assertSame(substr(string: $source, offset: 2, length: 6), $tokens[0]->lexeme);
        self::assertSame(2, $tokens[2]->span->start->line);
        self::assertSame(3, $tokens[2]->span->start->column);
    }

    /** @return iterable<string, array{string}> */
    public static function snippets(): iterable
    {
        foreach ([
            '0x0aF_9; 0XABC_def;',
            '0o0_7; 0O7654321;',
            '0b0_1; 0B1010;',
            '0; 123_456; .5; 1.0; 1e2; 1E+2; 1e-2;',
            '$x=0x9+0o7-0b1;',
            '$x = 1; /* ordinary */ $y = 2;',
            '$x = 1; /** doc */ $y = 2;',
            "\$x = 1; /* first\nsecond\nthird */ \$y = 2;",
            '$x=1; #? comment > here',
            '$x=1; //? comment > here',
            "\$x=1; #\n\$y=2;",
            "\$x=1; //\n\$y=2;",
            ' #[Example] $x;',
            "'a\\'b'; \"a\\\"b\";",
            "'a\nb'; \"c\nd\";",
            "\"a\\\nb\"; \$x;",
            '"abc" ; $after;',
            '(int) $x; ( float ) $y; (string) $z;',
            '(array) $x; (object) $y; (bool) $z;',
            '$café = 1; $变量 = 2;',
        ] as $index => $source) {
            yield 'snippet ' . $index => [$source];
        }
    }

    #[DataProvider('snippets')]
    #[Test]
    public function fragmentLexemesAndBytePositionsMatchNativeScanner(string $snippet): void
    {
        foreach (['', 'prefix ', "prefix\n\n  "] as $prefix) {
            $source = $prefix . $snippet;
            $bag = new DiagnosticBag();
            $actual = [];
            $lexer = new PhpLexer();

            foreach ($lexer->fragment(code: $source, offset: strlen($prefix), bag: $bag) as $token) {
                self::position($source, $token->span->start);
                self::position($source, $token->span->end);
                self::assertSame($token->lexeme, substr(string: $source, offset: $token->span->start->offset, length: $token->span->end->offset - $token->span->start->offset));
                if ($token->kind !== TokenKind::Eof) {
                    $actual[] = $token->lexeme;
                } else {
                    self::assertSame(strlen($source), $token->span->start->offset);
                }
            }

            self::assertSame(self::nativeLexemes($snippet), $actual, $snippet);
            self::assertSame([], $bag->errors());
        }
    }

    /** @return list<string> */
    private static function nativeLexemes(string $snippet): array
    {
        $expected = [];

        foreach (token_get_all('<?php ' . $snippet) as $token) {
            if (is_string($token)) {
                $expected[] = $token;
            } elseif (!in_array(needle: $token[0], haystack: [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], strict: true)) {
                $expected[] = $token[1];
            }
        }

        return $expected;
    }

    private static function position(string $source, Position $position): void
    {
        $prefix = substr(string: $source, offset: 0, length: $position->offset);
        $newline = strrpos($prefix, "\n");
        self::assertSame(substr_count($prefix, "\n") + 1, $position->line);
        self::assertSame($newline === false ? strlen($prefix) : strlen($prefix) - $newline - 1, $position->column);
    }

    /** @return iterable<string, array{string, TokenKind}> */
    public static function exactKinds(): iterable
    {
        yield 'hex' => ['0xAF_90', TokenKind::LiteralInteger];
        yield 'octal' => ['0o7_0', TokenKind::LiteralInteger];
        yield 'binary' => ['0b1_0', TokenKind::LiteralInteger];
        yield 'scientific' => ['1E-2', TokenKind::LiteralFloat];
        yield 'attribute at EOF' => ['#[', TokenKind::AttributeStart];
        yield 'public set' => ['public(set)', TokenKind::KwPublicSet];
        yield 'protected set' => ['protected(set)', TokenKind::KwProtectedSet];
        yield 'private set' => ['private(set)', TokenKind::KwPrivateSet];
        yield 'unset cast' => ['(unset)', TokenKind::CastUnset];
        yield 'string' => ["'abc'", TokenKind::LiteralString];
    }

    #[DataProvider('exactKinds')]
    #[Test]
    public function tokenAtExactEndOfInput(string $lexeme, TokenKind $kind): void
    {
        $tokens = iterator_to_array((new PhpLexer())->fragment('  ' . $lexeme, 2), false);
        self::assertCount(2, $tokens);
        self::assertSame($kind, $tokens[0]->kind);
        self::assertSame($lexeme, $tokens[0]->lexeme);
        self::assertSame(2 + strlen($lexeme), $tokens[0]->span->end->column);
        self::assertSame(TokenKind::Eof, $tokens[1]->kind);
    }

    #[Test]
    public function invalidByteDiagnosticUsesExactHexadecimalAndContinues(): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment(code: "  \x0b;", offset: 2, bag: $bag), false);
        self::assertCount(3, $tokens);
        self::assertSame(TokenKind::Error, $tokens[0]->kind);
        self::assertSame(TokenKind::Semicolon, $tokens[1]->kind);
        self::assertSame(TokenKind::Eof, $tokens[2]->kind);
        self::assertCount(1, $bag->errors());
        $error = $bag->errors()[0];
        self::assertSame(DiagnosticCode::INVALID_CHARACTER, $error->code);
        self::assertSame('Invalid character U+B', $error->message);
        self::assertSame(2, $error->span->start->offset);
        self::assertSame(3, $error->span->end->offset);
    }

    #[Test]
    public function unterminatedBlockCommentReportsOnlyItsOwnSpan(): void
    {
        $bag = new DiagnosticBag();
        $source = "prefix\n  /* first\nsecond";
        $tokens = iterator_to_array((new PhpLexer())->fragment(code: $source, offset: 9, bag: $bag), false);
        self::assertCount(1, $tokens);
        self::assertSame(TokenKind::Eof, $tokens[0]->kind);
        self::assertCount(1, $bag->errors());
        $error = $bag->errors()[0];
        self::assertSame(DiagnosticCode::UNTERMINATED_BLOCK_COMMENT, $error->code);
        self::assertSame(2, $error->span->start->line);
        self::assertSame(3, $error->span->end->line);
        self::assertSame(strlen($source), $error->span->end->offset);
    }
}
