<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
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

    #[Test]
    public function closeTagEndsLineComment(): void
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
            'halt compiler data' => ["<?php __halt_compiler(); <?php \x00 \"", ['OpenTag', 'Identifier', 'LeftParen', 'RightParen', 'Semicolon', 'InlineHtml']],
            'halt after a tag'   => ["<?php __halt_compiler() ?>\n<?php x", ['OpenTag', 'Identifier', 'LeftParen', 'RightParen', 'CloseTag', 'InlineHtml']],
            'halt after a ::'    => ['<?php A::__halt_compiler(); x;', ['OpenTag', 'Identifier', 'DoubleColon', 'Identifier', 'LeftParen', 'RightParen', 'Semicolon', 'InlineHtml']],
            'halting member'     => ['<?php $a->__halt_compiler(); x;', ['OpenTag', 'Variable', 'Arrow', 'Identifier', 'LeftParen', 'RightParen', 'Semicolon', 'Identifier', 'Semicolon']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('tokenCases')]
    #[Test]
    public function tokenisation(string $source, array $expected): void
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
            'heredoc label inside an interpolation' => ["<<<FOO\n\${\n    FOO\n}\nFOO"],
            'heredoc in an interpolation'          => ["<<<A\n{\$a[<<<A\nx\nA]}\nA"],
            'nowdoc in an interpolation'           => ["<<<A\n{\$a[<<<'A'\n{\$x}\nA]}\nA"],
            'heredoc escape before a line break'   => ["<<<A\nx\\\nA"],
            'brace in a heredoc key'               => ["<<<A\n{\$a['}']}\nA"],
            'indented heredoc label in code'       => ["<<<A\n  {\$a[\n  A\n  ]}\n  A"],
            'escaped heredoc interpolation'        => ["<<<A\n\\{\$a\nA"],
            'brace in a heredoc nested in braces'  => ["<<<A\n\${<<<B\n}\nA\nB}\nA"],
            'escape before a nested heredoc'       => ["<<<A\n\\x{\$b[<<<B\nA\nB]}\nA"],
            'brace left open in a nested nowdoc'   => ["<<<A\n{\$a[<<<'B'\n{\$x\nB]}\nA"],
            'brace left open in a nowdoc'          => ["<<<'A'\n{\$x\nA"],
        ];
    }

    #[DataProvider('interpolatedLiterals')]
    #[RequiresPhpExtension('tokenizer')]
    #[Test]
    public function anInterpolatedLiteralEndsWhereZendEndsIt(string $literal): void
    {
        $source = '<?php $x = ' . $literal . '; $y;';
        $cursor = (new PhpLexer())->stream($source);
        $tokens = [];

        while (!$cursor->isAtEnd()) {
            $tokens[] = $cursor->consume();
        }

        $kind = !\str_starts_with($literal, "<<<'") && ($literal[0] === '`' || \str_starts_with($literal, '<<<')) ? 'LiteralEncapsedString' : 'LiteralString';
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

    /**
     * Numbers whose end only Zend's digit groups decide: `_` stands between
     * two digits, a radix prefix and an exponent need a digit after them.
     *
     * @return array<string, array{string}>
     */
    public static function numbers(): array
    {
        return [
            'grouped digits'          => ['1_000 + 1_0.0_1e1_0 + .5_5 + 0_1'],
            'doubled separator'       => ['1__000'],
            'trailing separator'      => ['1_'],
            'separator after a radix' => ['0x_1 + 0b_1'],
            'grouped radix digits'    => ['0x1_F + 0b1_0 + 0o7_7 + 0O7 + 0B1'],
            'doubled radix separator' => ['0x1__F'],
            'radix without a digit'   => ['0x + 0b + 0o'],
            'separator after a dot'   => ['1._5'],
            'separator before a dot'  => ['1_.5'],
            'separator in exponent'   => ['1e_2 + 1e+_2 + 1_e2'],
            'exponent without digits' => ['1e + 1e+'],
            'float exponents'         => ['1.e3 + 1.5e+1_0 + 3e10 + 1E-5'],
            'past the integer range'  => ['0xFFFFFFFFFFFFFFFFF + 9223372036854775808'],
        ];
    }

    #[DataProvider('numbers')]
    #[RequiresPhpExtension('tokenizer')]
    #[Test]
    public function aNumberEndsWhereZendEndsIt(string $code): void
    {
        $source = "<?php {$code};";
        $zend   = [];

        foreach (\array_slice(token_get_all($source), 1) as $token) {
            $text = \is_array($token) ? $token[1] : $token;

            if (\trim($text) !== '') {
                $zend[] = $text;
            }
        }

        $cursor = (new PhpLexer())->stream($source);
        $cursor->consume();
        $ours = [];

        while (!$cursor->isAtEnd()) {
            $ours[] = $cursor->consume()->lexeme;
        }

        self::assertSame($zend, $ours);
    }

    #[Test]
    public function theDataAfterHaltCompilerEndsTheLineCount(): void
    {
        $tokens = iterator_to_array((new PhpLexer())->tokens("<?php\n__halt_compiler();\nline 3\nline 4 <?php x"), false);
        [$data, $eof] = \array_slice($tokens, -2);

        self::assertSame("\nline 3\nline 4 <?php x", $data->lexeme);
        self::assertSame([2, 18, 4, 14], [$data->span->start->line, $data->span->start->column, $data->span->end->line, $data->span->end->column]);
        self::assertSame([4, 14], [$eof->span->start->line, $eof->span->start->column]);
    }

    #[Test]
    public function aBinaryPrefixWithoutAStringLeavesTheNameWhereItWas(): void
    {
        $cursor = (new PhpLexer())->stream('<?php b<<<1;');
        $cursor->consume();
        $name = $cursor->consume();

        self::assertSame(['b', 6], [$name->lexeme, $name->span->start->column]);
        self::assertSame(['<<', 7], [$cursor->current()->lexeme, $cursor->current()->span->start->column]);
    }

    #[Test]
    public function aStringInAnInterpolationAdvancesLineTracking(): void
    {
        $cursor = (new PhpLexer())->stream("<?php \$a = \"{\$b[\"x\ny\"]}\nz\";\n\$c;");

        while (!$cursor->isAtEnd() && $cursor->current()->lexeme !== '$c') {
            $cursor->consume();
        }

        self::assertSame(4, $cursor->current()->span->start->line);
        self::assertSame(0, $cursor->current()->span->start->column);
    }

    #[Test]
    public function anUnterminatedStringInAnInterpolationLeavesTheLiteralOpen(): void
    {
        $bag = new DiagnosticBag();
        iterator_to_array((new PhpLexer())->tokens('<?php "{$a["k}";', $bag), false);

        self::assertSame(['Unterminated string literal'], array_map(static fn($d): string => $d->message, $bag->errors()));
    }

    #[Test]
    public function heredocAdvancesLineTracking(): void
    {
        $cursor = (new PhpLexer())->stream("<?php \$a = <<<EOT\none\ntwo\nEOT;\n\$b;");

        while (!$cursor->isAtEnd() && $cursor->current()->lexeme !== '$b') {
            $cursor->consume();
        }

        self::assertSame(5, $cursor->current()->span->start->line);
        self::assertSame(TokenKind::Variable, $cursor->current()->kind);
    }
}
