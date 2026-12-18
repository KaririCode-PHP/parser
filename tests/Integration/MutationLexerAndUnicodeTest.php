<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationLexerAndUnicodeTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function fragments(): iterable
    {
        yield 'hex and radix delimiters' => ["\n\n  \$a = 0xA_F + 0X0a9 - 0o7_0 + 0O12 + 0b1_0 + 0B01; Z", 4];
        yield 'floating exponents' => ["first\n\n   1e+2; 1E-3; 1e4; .5; 1.0; 123;", 10];
        yield 'leading offset on first line' => ['prefix 0xFF; 0o17; 0b11;', 7];
        yield 'attribute after indentation' => ["\n    #[A] \$x; public(set) private(set) protected(set)", 5];
        yield 'line comments and closing tag' => ["\n  # question? greater> ok\n  \$a; // close ?>tail", 3];
        yield 'single terminal hash' => ['prefix #', 7];
        yield 'terminal attribute opener' => ['prefix #[', 7];
        yield 'escaped physical newline' => ["\n  \"a\\\nb\"; \$next;", 3];
        yield 'multiline comment' => ["\n  /* one\n two */ \$x; // end", 3];
        yield 'heredoc line arithmetic' => ["\n  <<<TXT\nhello\nTXT;\n  \$x;", 3];
        yield 'binary and unicode identifier' => ["\n  \$é; \$名;", 3];
    }

    #[DataProvider('fragments')]
    #[Test]
    public function everyFragmentTokenHasExactByteSpan(string $source, int $offset): void
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->fragment(code: $source, offset: $offset, bag: $bag), false);
        self::assertNotEmpty($tokens);
        self::assertSame(TokenKind::Eof, $tokens[count($tokens) - 1]->kind);
        $previous = $offset;

        foreach ($tokens as $token) {
            self::assertGreaterThanOrEqual($previous, $token->span->start->offset);
            self::assertSame($token->lexeme, substr(string: $source, offset: $token->span->start->offset, length: $token->span->end->offset - $token->span->start->offset));
            self::assertPosition($source, $token->span->start);
            self::assertPosition($source, $token->span->end);
            $previous = $token->span->end->offset;
        }

        self::assertSame(strlen($source), $previous);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function numericCases(): iterable
    {
        yield 'hex' => ['0x0aF_9;tail', ['0x0aF_9', ';', 'tail', '']];
        yield 'octal' => ['0O7_0+8', ['0O7_0', '+', '8', '']];
        yield 'binary' => ['0b1_0-2', ['0b1_0', '-', '2', '']];
        yield 'exponent' => ['1e+2;1E-3;1e4', ['1e+2', ';', '1E-3', ';', '1e4', '']];
        yield 'radix stops before invalid digit' => ['0xFz 0o78 0b102', ['0xF', 'z', '0o7', '8', '0b10', '2', '']];
    }

    /** @param list<string> $expected */
    #[DataProvider('numericCases')]
    #[Test]
    public function radixLexemesAndDelimiters(string $source, array $expected): void
    {
        $tokens = iterator_to_array((new PhpLexer())->fragment($source, 0), false);
        self::assertSame($expected, array_map(static fn(Token $token): string => $token->lexeme, $tokens));
        self::assertSame(TokenKind::Eof, $tokens[count($tokens) - 1]->kind);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unicodeCases(): iterable
    {
        yield 'ASCII upper boundary' => ['7F', "\x7F"];
        yield 'two byte lower boundary' => ['80', "\xC2\x80"];
        yield 'two byte mixed bits' => ['2AB', "\xCA\xAB"];
        yield 'two byte upper boundary' => ['7FF', "\xDF\xBF"];
        yield 'three byte lower boundary' => ['800', "\xE0\xA0\x80"];
        yield 'three byte mixed bits' => ['20AC', "\xE2\x82\xAC"];
        yield 'three byte upper boundary' => ['FFFF', "\xEF\xBF\xBF"];
        yield 'four byte lower boundary' => ['10000', "\xF0\x90\x80\x80"];
        yield 'four byte mixed bits' => ['1F642', "\xF0\x9F\x99\x82"];
        yield 'four byte high plane' => ['10FFFF', "\xF4\x8F\xBF\xBF"];
    }

    #[DataProvider('unicodeCases')]
    #[Test]
    public function unicodeEscapeDecodingUsesCorrectUtf8Bytes(string $hex, string $expected): void
    {
        $node = self::interpolated('"\u{' . $hex . '}$x"');
        $parts = $node->parts();
        self::assertCount(2, $parts);
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame($expected, $parts[0]->value());
        self::assertSame(TokenKind::EncapsedStringPart, $parts[0]->literalKind());
    }

    #[Test]
    public function interpolationKeepsEscapeDelimiterAndAdjacentExpressionBoundaries(): void
    {
        $node = self::interpolated('"\`$x$y"');
        $parts = $node->parts();
        self::assertCount(3, $parts);
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame('\`', $parts[0]->value());
        $node = self::interpolated('"$x$y"');
        self::assertCount(2, $node->parts());
        $node = self::interpolated('"\101\x42\n$x"');
        $parts = $node->parts();
        self::assertInstanceOf(LiteralNode::class, $parts[0]);
        self::assertSame("AB\n", $parts[0]->value());
    }

    private static function interpolated(string $source): InterpolatedStringNode
    {
        $result = (new PhpParser())->parse('<?php ' . $source . ';');
        self::assertFalse($result->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $node = $result->ast->statements()[0]->children()[0];
        self::assertInstanceOf(InterpolatedStringNode::class, $node);

        return $node;
    }

    private static function assertPosition(string $source, Position $position): void
    {
        $prefix = substr($source, 0, $position->offset);
        $line = strrpos($prefix, "\n");
        self::assertSame(1 + substr_count($prefix, "\n"), $position->line);
        self::assertSame($line === false ? strlen($prefix) : strlen($prefix) - $line - 1, $position->column);
    }
}
