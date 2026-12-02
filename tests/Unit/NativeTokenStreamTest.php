<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Lexer\NativeTokenStream;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The indexed path against the streaming one: NativeTokenStream yields
 * PhpLexer's tokens or declines the source, and a parse over its columns
 * builds the tree and the diagnostics the streaming cursor builds.
 */
final class NativeTokenStreamTest extends TestCase
{
    /** @return array<string, array{string, bool}> the source; whether the projection takes it */
    public static function sources(): array
    {
        $sources = [];
        $files   = glob(__DIR__ . '/../Fixtures/*.php');

        foreach ($files === false ? [] : $files as $file) {
            $sources['fixture ' . basename($file)] = [(string) file_get_contents($file), true];
        }

        return $sources + [
            'casts' => ['<?php $a = (int) $b; $c = ( string )$d; $e = (bool)$f; $g = (array) $h;', true],
            'void cast' => ['<?php (void) f(); ( void ) g();', true],
            'group use' => ['<?php use Foo\{Bar, Baz as Q}; use \Foo\{A};', true],
            'yield from' => ['<?php function g() { yield from h(); yield $x; }', true],
            'asymmetric visibility' => ['<?php class A { public private(set) int $x = 1; }', true],
            'interpolation' => ['<?php $s = "a $b {$c[\'k\']} ${d} $e->f $g[0] \x41 \u{1F600}"; $t = `ls $dir`;', true],
            'heredoc' => ["<?php \$h = <<<EOT\n  a \$b {\$c}\n  EOT;\n\$n = <<<'X'\nraw \$x\nX;\n", true],
            'numbers' => ['<?php $n = [0x1F, 0o17, 0b101, 1_000, 1.5e-3, .5, 7E10, 017, 1e+5];', true],
            'names' => ['<?php namespace A\B; use function \strlen; $x = \A\f(namespace\g(), static::h(), self::$i, parent::j());', true],
            'comments' => ["<?php // line\n# hash\n/* block */\n/** doc */\n\$a = 1; #[Attr] function f() {}", true],
            'inline html' => ["<html><?php echo 1 ?>\n<p><?= \$x ?></p>", true],
            'pipe' => ['<?php $r = $x |> strlen(...);', true],
            'operators' => ['<?php $a ??= $b?->c ?? $d <=> $e ** 2; $f = $g instanceof H && !$i || $j xor $k; $l .= $m << 1 >> 2; $n = [...$o, ...$p];', true],
            'variable variables' => ['<?php $$a = ${\'b\'}; $c->{$d}();', true],
            'attribute after arrow' => ['<?php $a->#[b];', false],
            'unterminated comment' => ['<?php $a = 1; /* open', false],
            'bare carriage return' => ["<?php \$a = 1;\r\$b = 2;", false],
            'octal escape above 377' => ['<?php $s = "\400";', false],
            'halt compiler' => ["<?php echo 1; __halt_compiler(); raw \x00 bytes", false],
        ];
    }

    /** @return array<string, array{string}> */
    public static function parses(): array
    {
        return \array_map(static fn(array $case): array => [$case[0]], self::sources());
    }

    #[DataProvider('sources')]
    public function testProjectionYieldsPhpLexerTokensOrDeclines(string $source, bool $accepted): void
    {
        $native = (new NativeTokenStream())->tokens($source);

        if (!$accepted) {
            self::assertNull($native);

            return;
        }

        self::assertNotNull($native);
        self::assertEquals(iterator_to_array((new PhpLexer())->tokens($source), false), $native);
    }

    #[DataProvider('parses')]
    public function testIndexedParseBuildsTheStreamingParse(string $source): void
    {
        $parser   = new PhpParser();
        $indexed  = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $streamed = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));

        self::assertSame(serialize([$streamed->ast, $streamed->diagnostics->all()]), serialize([$indexed->ast, $indexed->diagnostics->all()]));
    }
}
