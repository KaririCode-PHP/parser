<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Lexer regressions found by running real PHP (4.0.1 review) ───────

final class LexerRegressionTest extends TestCase
{
    /** @return list<string> */
    private static function kinds(string $source): array
    {
        $cursor = (new PhpLexer())->stream($source);
        $kinds  = [];

        while (!$cursor->isAtEnd()) {
            $kinds[] = $cursor->consume()->kind->name;
        }

        return $kinds;
    }

    public function testCloseTagEndsLineComment(): void
    {
        // php.net: a one-line comment ends at the newline OR the close tag.
        $this->assertSame(['OpenTag', 'CloseTag', 'InlineHtml'], self::kinds("<?php // note ?>html"));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function tokenCases(): array
    {
        return [
            'hash comment'     => ["<?php # c\n1;", ['OpenTag', 'LiteralInteger', 'Semicolon']],
            'attribute opener' => ['<?php #[A]', ['OpenTag', 'AttributeStart', 'Identifier', 'RightBracket']],
            'cast with spaces' => ['<?php ( int )$x;', ['OpenTag', 'CastInt', 'Variable', 'Semicolon']],
            'alias casts'      => ['<?php (integer)(boolean)(double)(binary)$x;', ['OpenTag', 'CastInt', 'CastBool', 'CastFloat', 'CastString', 'Variable', 'Semicolon']],
            'not a cast'       => ['<?php (Foo)', ['OpenTag', 'LeftParen', 'Identifier', 'RightParen']],
            'flexible heredoc' => ["<?php \$a = <<<EOT\n    x {\$y}\n    EOT;", ['OpenTag', 'Variable', 'Assign', 'LiteralEncapsedString', 'Semicolon']],
            'nowdoc'           => ["<?php <<<'N'\nraw \$x\nN;", ['OpenTag', 'LiteralString', 'Semicolon']],
            'utf-8 identifier' => ['<?php $ação = café();', ['OpenTag', 'Variable', 'Assign', 'Identifier', 'LeftParen', 'RightParen', 'Semicolon']],
            'backtick'         => ['<?php `ls`;', ['OpenTag', 'LiteralEncapsedString', 'Semicolon']],
            'die is exit'      => ['<?php die;', ['OpenTag', 'KwExit', 'Semicolon']],
            'shift not heredoc'=> ['<?php 1 << 2;', ['OpenTag', 'LiteralInteger', 'ShiftLeft', 'LiteralInteger', 'Semicolon']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('tokenCases')]
    public function testTokenisation(string $source, array $expected): void
    {
        $this->assertSame($expected, self::kinds($source));
    }

    public function testHeredocAdvancesLineTracking(): void
    {
        $cursor = (new PhpLexer())->stream("<?php \$a = <<<EOT\none\ntwo\nEOT;\n\$b;");

        while (!$cursor->isAtEnd() && $cursor->current()->lexeme !== '$b') {
            $cursor->consume();
        }

        $this->assertSame(5, $cursor->current()->span->start->line);
        $this->assertSame(TokenKind::Variable, $cursor->current()->kind);
    }
}
