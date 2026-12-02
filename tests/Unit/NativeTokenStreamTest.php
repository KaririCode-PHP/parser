<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\NativeTokenStream;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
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
            'double-quoted constant strings' => ['<?php $a = "plain"; $b = "esc \\" q \\\\"; $c = \'x\'; $d = "";', true],
            'crlf line endings' => ["<?php\r\n\$a = 1;\r\n// c\r\n\$b = \"x\";\r\n", true],
            'uppercase open tag' => ['<?PHP $a = 1;', true],
            'uppercase casts' => ['<?php $a = (INT) $b; $c = (Float)$d; $e = ( BOOL ) $f;', true],
            'uppercase number prefixes' => ['<?php $n = [0X1F, 0O17, 0B101];', true],
            'exponents and fractions' => ['<?php $n = [1E5, 1e-5, 1.5E+3, 1e5, 1_000.000_1, 0.5, .5, 7.];', true],
            'yield from spellings' => ["<?php function g() { YIELD FROM b(); Yield\nFrom c(); yield from d(); }", true],
            'dollar before name' => ['<?php $$a = ${\'b\'} . $$c;', true],
            'pipe spacing' => ['<?php $a = $b | > $c; $d = $e || $f; $g = $h |> f(...) |> g(...);', true],
            'cast spellings' => ["<?php \$a = ( int )\$b; \$c = (\tinteger\t) \$d; \$e = (boolean) \$f; \$g = (double) \$h; \$i = (binary) \$j; \$k = (foo) \$l; \$m = (string)\$n; \$o = (array) \$p; \$q = (object) \$r; \$s = (unset) \$t;", true],
            'void cast spellings' => ['<?php (void) f(); ( void ) g(); (VOID) h(); (void)i();', true],
            'comment edges' => ["<?php /**/ \$a = 1; /***/ #c\n#[A] function f() {} /* x */ // end", true],
            'heredoc variants' => ["<?php \$a = <<<\"EOT\"\n  x {\$b} \$c[0] \$d->e\n  EOTX\n  EOT;\n\$f = [<<<'N'\nraw \$x\nN, 2];\n\$g = <<<EOT\nEOT;\n", true],
            'interpolation edges' => ['<?php $s = "${b} \\{$i}"; $u = "{$j[\'k\']}"; $t = `x {$y} $z`;', true],
            'name runs' => ['<?php namespace A\B; use A\{B, C\D}; use function A\{e, f}; namespace\f(); \A\B::c(); A\B\C::d(); $x instanceof \Stringable;', true],
            'open and close tags' => ["<?php echo 1 ?>\nhtml<?= 2 ?>\n<?PHP echo 3; ?><?php echo 4;", true],
            'tab after open tag' => ["<?php\t\$a = 1;", true],
            'parenthesis before name' => ['<?php f(a); (b); ( c ); (D\E); (new F);', true],
            'property hooks and keywords' => ['<?php class P { public string $n { get => $this->n; set(string $v) { $this->n = $v; } } public function list() {} public function yield() {} }', true],
            'members named like keywords' => ['<?php $o->private(); $o->yield; $o->public = 1; X::protected();', true],
            'uppercase asymmetric visibility' => ['<?php class A { PUBLIC(SET) int $x; Protected(Set) int $y; PRIVATE(set) int $z; }', false],
            'bare exponent' => ['<?php $n = 1e;', false],
            'comment between yield and from' => ['<?php function g() { yield /* c */ from d(); }', false],
            'dollar before digit' => ['<?php $$a = 1; $1;', false],
            'double-quoted key in interpolation' => ['<?php $s = "{$a["k"]}";', false],
            'binary strings' => ['<?php $a = b\'x\'; $b = B"y";', false],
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

    /** @return array<string, array{string}> */
    public static function multiLineSources(): array
    {
        return [
            'lines, strings and heredoc' => ["<?php\n\$a = \"one\ntwo\";\n\$b = <<<EOT\n  x \$c\n  EOT;\n\n  \$d = f(\$a, \$b) + 1;\n"],
            'crlf and a multi-line comment' => ["<?php\r\n/* a\r\n b */ \$a = [1,\r\n 2];\r\n\$b = 'x\r\ny';\r\n"],
            'html around code' => ["<p>\n<?php echo \$a ?>\n<b><?= f(1,\n2) ?></b>\n"],
        ];
    }

    #[DataProvider('multiLineSources')]
    public function testColumnarCursorSpansMatchTheLexerTokens(string $source): void
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);
        $cursor = TokenCursor::fromColumns($columns);
        $last   = \count($tokens) - 1;

        foreach ($tokens as $i => $token) {
            self::assertEquals($token->span, $cursor->spanOf($i), 'span of token ' . $i);
            self::assertSame($cursor->spanOf($i), $cursor->spanOf($i), 'one span per token ' . $i);

            foreach ([0, 1, 2, $last - $i] as $distance) {
                $j = $i + $distance;

                if ($j > $last) {
                    continue;
                }

                $joined = $cursor->join($i, $j);
                self::assertEquals(Span::merge($token->span, $tokens[$j]->span), $joined, \sprintf('join(%d, %d)', $i, $j));
                self::assertEquals(Span::merge($tokens[$j]->span, $token->span), $cursor->join($j, $i), \sprintf('join(%d, %d)', $j, $i));
                self::assertEquals(Span::merge($token->span, $tokens[$j]->span), $cursor->join($token->span, $j));
                self::assertEquals(Span::merge($token->span, $tokens[$j]->span), $cursor->join($i, $tokens[$j]->span));

                if ($i < $j && $tokens[$j]->lexeme !== '') {
                    self::assertSame($cursor->spanOf($i)->start, $joined->start, 'shared start ' . $i);
                    self::assertSame($cursor->spanOf($j)->end, $joined->end, 'shared end ' . $j);
                }
            }
        }

        $origin = new Position(line: 0, column: 0, offset: 0);
        self::assertEquals(Span::merge(new Span($origin, $origin), $tokens[0]->span), $cursor->join($last + 3, 0));
        self::assertEquals(Span::merge($tokens[0]->span, new Span($origin, $origin)), $cursor->join(0, $last + 3));
    }

    #[DataProvider('multiLineSources')]
    public function testColumnarCursorWalksTheLexerTokens(string $source): void
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);
        $cursor = TokenCursor::fromColumns($columns);

        foreach ($tokens as $i => $token) {
            if ($token->kind === TokenKind::Eof) {
                break;
            }

            $next = $tokens[$i + 1];
            self::assertSame($token->kind, $cursor->kind());
            self::assertSame($token->lexeme, $cursor->lexeme());
            self::assertEquals($token->span, $cursor->currentSpan());
            self::assertEquals($token->span, $cursor->spanOf($cursor->currentHandle()));
            self::assertSame($next->kind, $cursor->peekKind(1));
            self::assertSame($next->lexeme, $cursor->peekLexeme(1));
            self::assertTrue($cursor->check($token->kind));

            match ($i % 6) {
                0 => self::assertEquals($token->span, $cursor->consumeSpan()),
                1 => self::assertEquals($token->span, $cursor->spanOf($cursor->consumeHandle())),
                2 => self::assertSame($token->lexeme, $cursor->consumeLexeme()),
                3 => self::assertEquals($token->span, $cursor->spanOf($cursor->expectHandle($token->kind))),
                4 => self::assertEquals($token->span, $cursor->expectSpan($token->kind)),
                default => self::assertTrue($cursor->accept($token->kind)),
            };

            self::assertEquals($token->span, $cursor->previousSpan());
            self::assertEquals($token->span, $cursor->spanOf($cursor->previousHandle()));
            self::assertSame($token->lexeme, $cursor->previousLexeme());
            self::assertSame($token->kind, $cursor->previousKind());
            self::assertEquals($token, $cursor->previous());
        }

        self::assertSame(TokenKind::Eof, $cursor->kind());
        self::assertFalse($cursor->accept(TokenKind::Semicolon));
    }

    #[DataProvider('parses')]
    public function testIndexedParseBuildsTheStreamingParse(string $source): void
    {
        $parser   = new PhpParser();
        $indexed  = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $streamed = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));

        self::assertSame(serialize([$streamed->ast, $streamed->diagnostics->all()]), serialize([$indexed->ast, $indexed->diagnostics->all()]));
    }

    public function testParserRemainsUsableWithoutOptionalTokenizer(): void
    {
        $autoload = \realpath(__DIR__ . '/../../vendor/autoload.php');
        self::assertNotFalse($autoload);

        $code = <<<'PHP'
            if (class_exists(\PhpToken::class, false)) {
                echo "built-in tokenizer";
                exit(77);
            }
            require $argv[1];
            $source = '<?php $a = 1 + 2;';
            $native = new \KaririCode\Parser\Lexer\NativeTokenStream();
            if ($native->columns($source) !== null || $native->tokens($source) !== null) {
                exit(2);
            }
            $parser = new \KaririCode\Parser\Parser\PhpParser();
            $config = new \KaririCode\Parser\ValueObject\ParseConfig(bind: false, typeCheck: false);
            $indexed = $parser->parse($source, $config);
            $streamed = $parser->parse($source, new \KaririCode\Parser\ValueObject\ParseConfig(
                bind: false, typeCheck: false, limits: new \KaririCode\Parser\ValueObject\ResourceLimits(),
            ));
            if ($indexed->ast === null || $indexed->hasErrors() ||
                serialize([$indexed->ast, $indexed->diagnostics->all()]) !==
                serialize([$streamed->ast, $streamed->diagnostics->all()])) {
                exit(3);
            }
            echo "fallback ok";
            PHP;
        $process = \proc_open(
            [\PHP_BINARY, '-n', '-r', $code, $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = \stream_get_contents($pipes[1]);
        $error = \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $status = \proc_close($process);

        if ($status === 77) {
            self::markTestSkipped('Tokenizer is built into this PHP binary');
        }

        self::assertSame(0, $status, (string) $error);
        self::assertSame('fallback ok', $output);
    }

    public function testColumnarNavigationPreservesRecoveryAndTokenIdentity(): void
    {
        $source = '<?php $a = 1;';
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);
        $bag = new \KaririCode\Parser\Diagnostic\DiagnosticBag();
        $cursor = TokenCursor::fromColumns($columns, $bag);
        $tokens = \iterator_to_array((new PhpLexer())->tokens($source), false);

        self::assertSame(0, $cursor->bufferedCount());
        $kind = $tokens[0]->kind;
        self::assertSame($kind, $cursor->kind());
        self::assertSame($tokens[0]->lexeme, $cursor->lexeme());
        self::assertSame(0, $cursor->bufferedCount());
        $handle = $cursor->currentHandle();
        self::assertSame(0, $handle);
        $mark = $cursor->mark();
        self::assertSame(0, $mark);
        $first = $cursor->current();
        self::assertSame($first, $cursor->peek());
        self::assertSame(1, $cursor->bufferedCount());

        $cursor->expectKind(TokenKind::Eof);
        self::assertSame(0, $cursor->position());
        self::assertSame(1, $bag->errorCount());
        self::assertSame(10, $bag->cascadeRemaining);

        self::assertTrue($cursor->accept($kind));
        self::assertSame(1, $cursor->position());
        self::assertSame(9, $bag->cascadeRemaining);
        self::assertSame($first, $cursor->previous());
        $cursor->restore($mark);
        self::assertSame(0, $cursor->position());
        self::assertSame($first, $cursor->reread());
        self::assertSame($first->span, $cursor->spanOf($handle));
        self::assertFalse($cursor->accept(TokenKind::Eof));
        self::assertSame(0, $cursor->position());
        self::assertSame(9, $bag->cascadeRemaining);

        $cursor->advance();
        self::assertSame(8, $bag->cascadeRemaining);
        $next = $cursor->consumeHandle();
        self::assertSame(1, $next);
        self::assertSame(7, $bag->cascadeRemaining);
        self::assertEquals($tokens[1]->span, $cursor->spanOf($next));
        self::assertSame(1, $cursor->bufferedCount());
    }
}
