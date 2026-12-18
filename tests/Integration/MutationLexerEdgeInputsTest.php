<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Inputs at the edges of the scanner's byte classes, which no other test
 * reached: the last lowercase letter and the first high byte as the start
 * of a name, a slash as the last byte, a backslash right after a variable.
 * The full gate had left their mutants skipped, unseen behind slower tests
 * (docs/quality/mutation-undecided-lexer-record.md).
 */
final class MutationLexerEdgeInputsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function nameStarts(): iterable
    {
        foreach (['a', 'z', 'zoo', 'A', 'Z', '_', "\x80", "\x80abc", "\xff"] as $name) {
            yield bin2hex($name) => [$name];
        }
    }

    #[DataProvider('nameStarts')]
    #[Test]
    public function everyByteThatStartsAZendLabelStartsAName(string $name): void
    {
        $source = '<?php ' . $name . ';';
        $native = token_get_all($source);
        self::assertSame([T_STRING, $name], [$native[1][0] ?? null, $native[1][1] ?? null]);

        $tokens = self::lex($source);
        self::assertSame([TokenKind::OpenTag, TokenKind::Identifier, TokenKind::Semicolon, TokenKind::Eof], self::kinds($tokens));
        self::assertSame($name, $tokens[1]->lexeme);
        self::assertSame([6, 6 + \strlen($name)], [$tokens[1]->span->start->offset, $tokens[1]->span->end->offset]);
    }

    /** @return iterable<string, array{string, list<TokenKind>}> */
    public static function trailingSlashes(): iterable
    {
        yield 'after an operand' => ['<?php 1/', [TokenKind::OpenTag, TokenKind::LiteralInteger, TokenKind::Slash, TokenKind::Eof]];
        yield 'alone' => ['<?php /', [TokenKind::OpenTag, TokenKind::Slash, TokenKind::Eof]];
    }

    /** @param list<TokenKind> $kinds */
    #[DataProvider('trailingSlashes')]
    #[Test]
    public function aSlashAsTheLastByteIsDivisionAndReadsNothingPastTheSource(string $source, array $kinds): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $tokens = self::lex($source);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame($kinds, self::kinds($tokens));
        self::assertSame('/', $tokens[\count($tokens) - 2]->lexeme);
        self::assertSame(\strlen($source), $tokens[\count($tokens) - 2]->span->end->offset);
    }

    #[Test]
    public function aVariableEndsBeforeABackslash(): void
    {
        $source = '<?php $a\\b;';
        $native = token_get_all($source);
        self::assertSame([T_VARIABLE, '$a'], [$native[1][0] ?? null, $native[1][1] ?? null]);
        self::assertSame([T_NAME_FULLY_QUALIFIED, '\\b'], [$native[2][0] ?? null, $native[2][1] ?? null]);

        $tokens = self::lex($source);
        self::assertSame([TokenKind::OpenTag, TokenKind::Variable, TokenKind::FullyQualifiedName, TokenKind::Semicolon, TokenKind::Eof], self::kinds($tokens));
        self::assertSame(['$a', '\\b'], [$tokens[1]->lexeme, $tokens[2]->lexeme]);
    }

    /** @return list<Token> */
    private static function lex(string $source): array
    {
        $bag = new DiagnosticBag();
        $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);
        self::assertSame([], $bag->all());

        return $tokens;
    }

    /**
     * @param list<Token> $tokens
     * @return list<TokenKind>
     */
    private static function kinds(array $tokens): array
    {
        return array_map(static fn(Token $token): TokenKind => $token->kind, $tokens);
    }
}
