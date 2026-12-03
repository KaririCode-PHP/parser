<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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
        self::assertSame(['OpenTag', 'CloseTag', 'InlineHtml'], self::kinds("<?php // note ?>html"));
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
            'quoted key in braces' => ['<?php "{$a["k"]}";', ['OpenTag', 'LiteralString', 'Semicolon']],
            'nested interpolation' => ['<?php "{$a["{$b[\'}\']}"]}" . 1;', ['OpenTag', 'LiteralString', 'Concat', 'LiteralInteger', 'Semicolon']],
            'comments in braces'   => ["<?php \"{\$a /* } \" */ # }\n}\";", ['OpenTag', 'LiteralString', 'Semicolon']],
            'escaped dollar brace' => ['<?php "\\${a" . "x";', ['OpenTag', 'LiteralString', 'Concat', 'LiteralString', 'Semicolon']],
            'brace without dollar' => ['<?php "{a"; 1;', ['OpenTag', 'LiteralString', 'Semicolon', 'LiteralInteger', 'Semicolon']],
            'single quotes stay flat' => ["<?php '{\$a[\"k\"]}'; 1;", ['OpenTag', 'LiteralString', 'Semicolon', 'LiteralInteger', 'Semicolon']],
            'die is exit'      => ['<?php die;', ['OpenTag', 'KwExit', 'Semicolon']],
            'shift not heredoc' => ['<?php 1 << 2;', ['OpenTag', 'LiteralInteger', 'ShiftLeft', 'LiteralInteger', 'Semicolon']],
            'binary strings'    => ["<?php b'x'; B\"y \$z\"; b<<<E\nq\nE;\n", ['OpenTag', 'LiteralString', 'Semicolon', 'LiteralString', 'Semicolon', 'LiteralEncapsedString', 'Semicolon']],
            'binary nowdoc'     => ["<?php B<<<'E'\nq\nE;\n", ['OpenTag', 'LiteralString', 'Semicolon']],
            'b is a name'       => ['<?php b; b(); b . 1;', ['OpenTag', 'Identifier', 'Semicolon', 'Identifier', 'LeftParen', 'RightParen', 'Semicolon', 'Identifier', 'Concat', 'LiteralInteger', 'Semicolon']],
            'b then a shift'    => ['<?php b<<<1;', ['OpenTag', 'Identifier', 'ShiftLeft', 'Less', 'LiteralInteger', 'Semicolon']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('tokenCases')]
    public function testTokenisation(string $source, array $expected): void
    {
        self::assertSame($expected, self::kinds($source));
    }

    /**
     * Literals whose end only a scanner that nests strings, comments and
     * braces inside `{$…}` and `${…}` finds, as Zend's does.
     *
     * @return array<string, array{string}>
     */
    public static function interpolatedLiterals(): array
    {
        return [
            'interpolation then a lone brace'      => ['"{$a}{"'],
            'nested braces then a quote'           => ['"{$a->{\'b\'}["c"]}"'],
            'dollar brace'                         => ['"${a}"'],
            'dollar brace with a quoted brace'     => ['"${a["}"]}"'],
            'dollar and brace apart'               => ['"cost: $5 {x} $"'],
            'interpolation in a nested string'     => ['"{$a["{$b["c"]}"]}"'],
            'single quotes do not interpolate'     => ['"{$a[\'{$b\']}"'],
            'brace after a newline in a key'       => ["\"{\$a[\"x\n{y\"]}\""],
            'key opening with a brace'             => ['"{$a["{x"]}"'],
            'empty key'                            => ['"{$a[""]}"'],
            'hash comment ended at once'           => ["\"{\$a #\n}\""],
            'quote in a hash comment'              => ["\"{\$a # \"\n}\""],
            'quote in a line comment'              => ["\"{\$a // \"\n}\""],
            'interpolation in a line comment'      => ["\"{\$a // {\$\n}\""],
            'interpolation in a block comment'     => ['"{$a /* {$ */}"'],
            'slash star slash'                     => ['"{$a /*/ " */ }"'],
            'star in a block comment'              => ['"{$a /* * " */ }"'],
            'quote in a single-quoted key'         => ['"{$a[\'"\']}"'],
            'quote in a backtick key'              => ['"{$a[`"`]}"'],
            'brace in a double-quoted key'         => ['"{$a["}"]}"'],
            'division in a key'                    => ['"{$a[1 / 2]}"'],
            'comment before a division'            => ['"{$a[1 /* x *// 2]}"'],
            'quoted name of a dollar brace in a key' => ['"{$a["${"k"}"]}"'],
            'backtick around a backtick key'       => ['`ls {$a["`"]}`'],
            'escaped backslash then interpolation' => ['"\\\\{$a}"'],
            'escaped dollar then brace'            => ['"\\${a}"'],
        ];
    }

    #[DataProvider('interpolatedLiterals')]
    #[RequiresPhpExtension('tokenizer')]
    public function testAnInterpolatedLiteralEndsWhereZendEndsIt(string $literal): void
    {
        $source = '<?php $x = ' . $literal . '; $y;';
        $cursor = (new PhpLexer())->stream($source);
        $tokens = [];

        while (!$cursor->isAtEnd()) {
            $tokens[] = $cursor->consume();
        }

        $kind = $literal[0] === '`' ? 'LiteralEncapsedString' : 'LiteralString';
        self::assertSame(['OpenTag', 'Variable', 'Assign', $kind, 'Semicolon', 'Variable', 'Semicolon'], array_map(static fn($t): string => $t->kind->name, $tokens));
        self::assertSame($literal, $tokens[3]->lexeme);

        // Zend's scanner, the oracle: its `;` before `$y` follows the same literal.
        $offset    = 0;
        $semicolon = [];

        foreach (token_get_all($source) as $token) {
            $text = \is_array($token) ? $token[1] : $token;

            if ($text === ';') {
                $semicolon[] = $offset;
            }

            $offset += \strlen($text);
        }

        self::assertSame(\strlen('<?php $x = ' . $literal), $semicolon[\count($semicolon) - 2]);
    }

    public function testABinaryPrefixWithoutAStringLeavesTheNameWhereItWas(): void
    {
        $cursor = (new PhpLexer())->stream('<?php b<<<1;');
        $cursor->consume();
        $name = $cursor->consume();

        self::assertSame(['b', 6], [$name->lexeme, $name->span->start->column]);
        self::assertSame(['<<', 7], [$cursor->current()->lexeme, $cursor->current()->span->start->column]);
    }

    public function testAStringInAnInterpolationAdvancesLineTracking(): void
    {
        $cursor = (new PhpLexer())->stream("<?php \$a = \"{\$b[\"x\ny\"]}\nz\";\n\$c;");

        while (!$cursor->isAtEnd() && $cursor->current()->lexeme !== '$c') {
            $cursor->consume();
        }

        self::assertSame(4, $cursor->current()->span->start->line);
        self::assertSame(0, $cursor->current()->span->start->column);
    }

    public function testAnUnterminatedStringInAnInterpolationLeavesTheLiteralOpen(): void
    {
        $bag = new DiagnosticBag();
        iterator_to_array((new PhpLexer())->tokens('<?php "{$a["k}";', $bag), false);

        self::assertSame(['Unterminated string literal'], array_map(static fn($d): string => $d->message, $bag->errors()));
    }

    public function testHeredocAdvancesLineTracking(): void
    {
        $cursor = (new PhpLexer())->stream("<?php \$a = <<<EOT\none\ntwo\nEOT;\n\$b;");

        while (!$cursor->isAtEnd() && $cursor->current()->lexeme !== '$b') {
            $cursor->consume();
        }

        self::assertSame(5, $cursor->current()->span->start->line);
        self::assertSame(TokenKind::Variable, $cursor->current()->kind);
    }
}
