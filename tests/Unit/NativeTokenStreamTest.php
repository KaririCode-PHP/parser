<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
        $files   = glob(__DIR__ . '/../Fixture/*.php');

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
            'fully qualified token after member identifier' => ['<?php $x->A\B;', true],
            'fully qualified token after consecutive separators' => ['<?php A\\B;', true],
            'fully qualified token after longer member identifier' => ['<?php $x->foo\A\B;', true],
            'comments' => ["<?php // line\n# hash\n/* block */\n/** doc */\n\$a = 1; #[Attr] function f() {}", true],
            'inline html' => ["<html><?php echo 1 ?>\n<p><?= \$x ?></p>", true],
            'pipe' => ['<?php $r = $x |> strlen(...);', true],
            'operators' => ['<?php $a ??= $b?->c ?? $d <=> $e ** 2; $f = $g instanceof H && !$i || $j xor $k; $l .= $m << 1 >> 2; $n = [...$o, ...$p];', true],
            'variable variables' => ['<?php $$a = ${\'b\'}; $c->{$d}();', true],
            'attribute after arrow' => ['<?php $a->#[b];', false],
            'unterminated comment' => ['<?php $a = 1; /* open', false],
            'bare carriage return' => ["<?php \$a = 1;\r\$b = 2;", false],
            'octal escape above 377' => ['<?php $s = "\400";', false],
            // Both lexers stop three tokens after `__halt_compiler`: the rest is one InlineHtml.
            'halt compiler' => ["<?php echo 1; __halt_compiler(); raw \x00 bytes <?php echo 2;", true],
            'halt compiler before a close tag' => ["<?php __HALT_COMPILER( /* c */ ) ?>\nPK\x03 <? x", true],
            'halt compiler at the end' => ['<?php __halt_compiler();', true],
            'halt data after a line break' => ["<?php echo 1;\n__halt_compiler();\ndata\n<?php x", true],
            // The tokenizer counts no open tag among the three tokens.
            'open tag in the halt countdown' => ['<?php __halt_compiler ?><?php (); data', true],
            'halt compiler after a static access and trivia' => ['<?php A:: /* c */ /** d */ __halt_compiler(); echo 2;', true],
            'halt compiler as a method' => ['<?php $o->__halt_compiler(); $o?->__halt_compiler(); echo 2;', true],
            'halt compiler as a static method' => ['<?php A::__halt_compiler(); echo 2;', true],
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
            // Both lexers read numbers as Zend's scanner does: `1` then `e`.
            'bare exponent' => ['<?php $n = 1e;', true],
            'misplaced separators' => ['<?php $n = [1__0, 1_, 0x_1, 1._5, 1e_2, 0x1__F];', true],
            'comment between yield and from' => ['<?php function g() { yield /* c */ from d(); }', false],
            'dollar before digit' => ['<?php $$a = 1; $1;', false],
            'double-quoted key in interpolation' => ['<?php $s = "{$a["k"]}";', true],
            'binary strings' => ['<?php $a = b\'x\'; $b = B"y";', false],
            'binary interpolated string' => ['<?php $b = b"$x {$y["k"]}";', false],
            'yield from after an arrow' => ['<?php $o->yield from;', false],
            'capitalised yield from after an arrow' => ['<?php $o->Yield from;', false],
            'yield FROM after an arrow' => ['<?php $o->yield FROM;', false],
            'yield, comment, from after an arrow' => ['<?php $o->yield /* c */ from;', false],
            'yield, doc comment, from after an arrow' => ['<?php $o->yield /** d */ from;', false],
            'yield member then a statement' => ['<?php $o->yield; from();', true],
            'yield member at the end' => ['<?php $o->yield', true],
            'keyword member before (set)' => ['<?php $o->list(set);', true],
            'private(set) after an arrow' => ['<?php $o->private(set);', false],
            'public(set) after an arrow' => ['<?php $o->public(set);', false],
            'public and protected set' => ['<?php class A { public(set) int $x; protected(set) int $y; }', true],
            'uppercase private set' => ['<?php class A { PRIVATE(set) int $x; }', true],
            'dollar before zero' => ['<?php $0;', false],
            'dollar before nine' => ['<?php $9;', false],
            'parenthesis at the end' => ['<?php f(', true],
            'void cast at the end' => ['<?php (void)', true],
            'pipe at the end' => ['<?php $a |', true],
            'pipe without spaces' => ['<?php $r = $x|>strlen(...);', true],
            'separator before a digit' => ['<?php A\1;', false],
            'separator before a separator' => ['<?php A\\\\B;', true],
            'name at the end' => ['<?php \A\B', true],
            'escaped quote before an interpolation' => ['<?php $s = "\"$a";', true],
            'escaped backslash before the close' => ['<?php $s = "$a\\\\";', true],
            'escaped quote before a close at the end' => ['<?php $s = "$a\""', true],
            'unterminated interpolation' => ['<?php $s = "$a', false],
            'backslash ending an unterminated interpolation' => ['<?php $s = "$a\\', false],
            'braces in an interpolation' => ['<?php $s = "{$a->{\'b\'}}";', true],
            'backticks in an interpolation' => ['<?php $s = "{$a(`ls`)}";', true],
            'heredoc in an interpolation' => ["<?php \$s = \"{\$a(<<<EOT\nx\nEOT)}\";", false],
            'string in a backtick interpolation' => ['<?php $x = `{$a("$b")}`;', true],
            'quoted offset in a simple interpolation' => ['<?php $s = "$a["k"]";', true],
            'binary heredoc' => ["<?php \$s = b<<<EOT\nx\nEOT;\n", false],
            'label line right before a heredoc' => ["<?php\nEOT\n. <<<EOT\nx \$y\nEOT;\n", true],
            'dollar braces' => ['<?php $s = "${a} ${b[\'c\']}";', true],
        ];
    }

    /** @return array<string, array{string}> */
    public static function parses(): array
    {
        return \array_map(static fn(array $case): array => [$case[0]], self::sources());
    }

    #[DataProvider('sources')]
    #[Test]
    public function projectionYieldsPhpLexerTokensOrDeclines(string $source, bool $accepted): void
    {
        $native = self::projected($source);

        if (!$accepted) {
            self::assertNull($native);

            return;
        }

        self::assertNotNull($native);
        // Rows, not objects: assertEquals() over the tokens of a large fixture
        // is quadratic in PHPUnit's comparator (31 s for write-context-cases.php),
        // and mutants that reach this case would hit Infection's timeout.
        self::assertSame(self::rows(iterator_to_array((new PhpLexer())->tokens($source), false)), self::rows($native));
    }

    /** @return array<string, array{string}> */
    public static function multiLineSources(): array
    {
        return [
            'lines, strings and heredoc' => ["<?php\n\$a = \"one\ntwo\";\n\$b = <<<EOT\n  x \$c\n  EOT;\n\n  \$d = f(\$a, \$b) + 1;\n"],
            'crlf and a multi-line comment' => ["<?php\r\n/* a\r\n b */ \$a = [1,\r\n 2];\r\n\$b = 'x\r\ny';\r\n"],
            'html around code' => ["<p>\n<?php echo \$a ?>\n<b><?= f(1,\n2) ?></b>\n"],
            'html starting with a newline' => ["<?php ?>\n\nfoo\n<?php \$a = 1;"],
        ];
    }

    #[DataProvider('multiLineSources')]
    #[Test]
    public function columnarCursorSpansMatchTheLexerTokens(string $source): void
    {
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);

        $tokens = iterator_to_array((new PhpLexer())->tokens($source), false);
        $cursor = TokenCursor::fromColumns($columns);
        $last   = \count($tokens) - 1;

        foreach ($tokens as $i => $token) {
            self::assertSameSpan($token->span, $cursor->spanOf($i), 'span of token ' . $i);
            self::assertSame($cursor->spanOf($i), $cursor->spanOf($i), 'one span per token ' . $i);

            foreach ([0, 1, 2, $last - $i] as $distance) {
                $j = $i + $distance;

                if ($j > $last) {
                    continue;
                }

                $joined = $cursor->join($i, $j);
                self::assertSameSpan(Span::merge($token->span, $tokens[$j]->span), $joined, \sprintf('join(%d, %d)', $i, $j));
                self::assertSameSpan(Span::merge($tokens[$j]->span, $token->span), $cursor->join($j, $i), \sprintf('join(%d, %d)', $j, $i));
                self::assertSameSpan(Span::merge($token->span, $tokens[$j]->span), $cursor->join($token->span, $j));
                self::assertSameSpan(Span::merge($token->span, $tokens[$j]->span), $cursor->join($i, $tokens[$j]->span));

                if ($i < $j && $tokens[$j]->lexeme !== '') {
                    self::assertEquals($cursor->spanOf($i)->start, $joined->start, 'start of token ' . $i);
                    self::assertEquals($cursor->spanOf($j)->end, $joined->end, 'end of token ' . $j);
                }
            }
        }

        $origin = new Position(line: 0, column: 0, offset: 0);
        self::assertSameSpan(Span::merge(new Span($origin, $origin), $tokens[0]->span), $cursor->join($last + 3, 0));
        self::assertSameSpan(Span::merge($tokens[0]->span, new Span($origin, $origin)), $cursor->join(0, $last + 3));
    }

    #[DataProvider('multiLineSources')]
    #[Test]
    public function columnarCursorWalksTheLexerTokens(string $source): void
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
            self::assertSameSpan($token->span, $cursor->currentSpan());
            self::assertSameSpan($token->span, $cursor->spanOf($cursor->currentHandle()));
            self::assertSame($next->kind, $cursor->peekKind(1));
            self::assertSame($next->lexeme, $cursor->peekLexeme(1));
            self::assertTrue($cursor->check($token->kind));

            match ($i % 6) {
                0 => self::assertSameSpan($token->span, $cursor->consumeSpan()),
                1 => self::assertSameSpan($token->span, $cursor->spanOf($cursor->consumeHandle())),
                2 => self::assertSame($token->lexeme, $cursor->consumeLexeme()),
                3 => self::assertSameSpan($token->span, $cursor->spanOf($cursor->expectHandle($token->kind))),
                4 => self::assertSameSpan($token->span, $cursor->expectSpan($token->kind)),
                default => self::assertTrue($cursor->accept($token->kind)),
            };

            self::assertSameSpan($token->span, $cursor->previousSpan());
            self::assertSameSpan($token->span, $cursor->spanOf($cursor->previousHandle()));
            self::assertSame($token->lexeme, $cursor->previousLexeme());
            self::assertSame($token->kind, $cursor->previousKind());
            self::assertSame([$token->kind, $token->lexeme], [$cursor->previous()->kind, $cursor->previous()->lexeme]);
            self::assertSameSpan($token->span, $cursor->previous()->span);
        }

        self::assertSame(TokenKind::Eof, $cursor->kind());
        self::assertFalse($cursor->accept(TokenKind::Semicolon));
    }

    #[DataProvider('parses')]
    #[Test]
    public function indexedParseBuildsTheStreamingParse(string $source): void
    {
        $parser   = new PhpParser();
        $indexed  = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $streamed = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));

        self::assertSame(CanonicalTree::of([$streamed->ast, $streamed->diagnostics->all()]), CanonicalTree::of([$indexed->ast, $indexed->diagnostics->all()]));
    }

    #[Test]
    public function parserRemainsUsableWithoutOptionalTokenizer(): void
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
            $native = new \KaririCode\Parser\Core\Lexer\NativeTokenStream();
            if ($native->columns($source) !== null) {
                exit(2);
            }
            $parser = new \KaririCode\Parser\Core\Parser\PhpParser();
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

    #[Test]
    public function columnarNavigationPreservesRecoveryAndTokenIdentity(): void
    {
        $source = '<?php $a = 1;';
        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);
        $bag = new \KaririCode\Parser\Core\Diagnostic\DiagnosticBag();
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
        self::assertSameSpan($tokens[1]->span, $cursor->spanOf($next));
        self::assertSame(1, $cursor->bufferedCount());
    }

    #[Test]
    public function spellingCacheStaysBoundedAndServesHits(): void
    {
        $native = new NativeTokenStream();
        $cache  = new \ReflectionProperty(NativeTokenStream::class, 'identifiers');
        $names  = \array_map(static fn(int $n): string => 'n' . $n, \range(1, 4096));

        self::assertNotNull($native->columns('<?php ' . \implode(';', $names) . ';'));
        $full = $cache->getValue($native);
        self::assertIsArray($full);
        self::assertCount(4096, $full, 'each spelling cached up to the bound');

        self::assertNotNull($native->columns('<?php n1; n2;'));
        $hit = $cache->getValue($native);
        self::assertIsArray($hit);
        self::assertCount(4096, $hit, 'hits leave a full cache alone');

        self::assertNotNull($native->columns('<?php fresh;'));
        self::assertSame(['fresh' => TokenKind::Identifier], $cache->getValue($native), 'a miss past the bound starts over');
    }

    #[Test]
    public function projectionReleasesColdStateAfterSuccessAndDecline(): void
    {
        $native = new NativeTokenStream();
        $found  = new \ReflectionProperty(NativeTokenStream::class, 'found');
        $halt   = new \ReflectionProperty(NativeTokenStream::class, 'haltData');
        $comments = new \KaririCode\Parser\Core\Lexer\CommentBuffer();

        self::assertNotNull($native->columns('<?php /* retained */ __halt_compiler(); raw', $comments));
        self::assertNotEmpty($comments->byToken);
        self::assertSame([], $found->getValue($native));
        self::assertNull($halt->getValue($native));

        self::assertSame(1, $native->halt, 'the row of the token that ended the source');

        self::assertNull($native->columns("<?php /** d */ __halt_compiler('\\400');"));
        self::assertSame([], $found->getValue($native));
        self::assertNull($halt->getValue($native));
    }

    #[Test]
    public function skipMarksOnlyTokensAfterStartUpToLast(): void
    {
        $native = \PhpToken::tokenize('<?php $a = 1;');
        $before = \array_map(static fn(\PhpToken $token): int => $token->id, $native);
        $skip   = new \ReflectionMethod(NativeTokenStream::class, 'skip');

        $skip->invoke(null, $native, 1, 3);

        self::assertSame($before[0], $native[0]->id);
        self::assertSame($before[1], $native[1]->id);
        self::assertSame(\T_WHITESPACE, $native[2]->id);
        self::assertSame(\T_WHITESPACE, $native[3]->id);
        self::assertSame($before[4], $native[4]->id);
    }

    #[Test]
    public function denseMultiTokenSourceAtIndexedBoundaryMatchesStreamingLexer(): void
    {
        $statement = "echo \"hello \$name {\$obj->name}\";\r\n";
        $source    = \str_pad('<?php ' . \str_repeat($statement, \intdiv(65_536 - 6, \strlen($statement))), 65_536, ' ');

        $columns = (new NativeTokenStream())->columns($source);
        self::assertNotNull($columns);
        self::assertCount(5_783, $columns[0]);

        $mixed = '<?php '
            . \str_repeat("echo \"a \$b {\$c->d}\";\n", 16)
            . \str_repeat("echo <<<EOT\nline \$x\nEOT;\n", 16)
            . \str_repeat("( void ) (\$x |> strlen(...));\n", 16);

        $projected = self::projected($mixed);
        self::assertNotNull($projected);

        $expected = \iterator_to_array((new PhpLexer())->tokens($mixed), false);
        self::assertSame(self::rows($expected), self::rows($projected));
    }

    #[Test]
    public function sourceTablesRetainAllAmbiguousSpellings(): void
    {
        $native = new NativeTokenStream();
        $method = new \ReflectionMethod(NativeTokenStream::class, 'tableForSource');

        foreach (['int', 'INTEGER', 'float', 'double', 'string', 'binary', 'bool', 'Boolean', 'array', 'object', 'unset', 'VOID'] as $spelling) {
            $table = $method->invoke($native, "<?php f( \t" . $spelling . "\t ); 'safe';");
            self::assertIsArray($table);
            self::assertNull($table[40]);
            self::assertSame(TokenKind::LiteralString, $table[\T_CONSTANT_ENCAPSED_STRING]);
        }

        foreach (["b'x'", 'b"x"', "B'x'", 'B"x"'] as $literal) {
            $table = $method->invoke($native, '<?php f(' . $literal . ');');
            self::assertIsArray($table);
            self::assertSame(TokenKind::LeftParen, $table[40]);
            self::assertNull($table[\T_CONSTANT_ENCAPSED_STRING]);
            self::assertNull($native->columns('<?php f(' . $literal . ');'));
        }

        $table = $method->invoke($native, "<?php (void) f(B'x');");
        self::assertIsArray($table);
        self::assertNull($table[40]);
        self::assertNull($table[\T_CONSTANT_ENCAPSED_STRING]);

        $table = $method->invoke($native, "<?php f('safe');");
        self::assertIsArray($table);
        self::assertSame(TokenKind::LeftParen, $table[40]);
        self::assertSame(TokenKind::LiteralString, $table[\T_CONSTANT_ENCAPSED_STRING]);
        $projected = self::projected("<?php f('safe');");
        self::assertNotNull($projected);
        self::assertSame(self::rows(\iterator_to_array((new PhpLexer())->tokens("<?php f('safe');"), false)), self::rows($projected));
    }

    #[Test]
    public function castPreflightIsIndependentOfLocale(): void
    {
        $original = \setlocale(\LC_CTYPE, '0');
        self::assertIsString($original);
        $source = '<?php (VOID) f(); ( INTEGER ) $x;';

        try {
            foreach (['C', 'tr_TR.UTF-8', 'tr_TR.utf8', 'tr_TR'] as $locale) {
                if (\setlocale(\LC_CTYPE, $locale) === false) {
                    continue;
                }
                $projected = self::projected($source);
                self::assertNotNull($projected);
                self::assertSame(self::rows(\iterator_to_array((new PhpLexer())->tokens($source), false)), self::rows($projected), $locale);
            }
        } finally {
            \setlocale(\LC_CTYPE, $original);
        }
    }

    /**
     * Each token as one string: its kind, its span and its lexeme, so that
     * assertSame() compares every field of every token strictly.
     *
     * @param list<Token> $tokens
     *
     * @return list<string>
     */
    private static function rows(array $tokens): array
    {
        return \array_map(
            static fn(Token $t): string => \sprintf(
                '%s %d:%d:%d-%d:%d:%d %s',
                $t->kind->name,
                $t->span->start->line,
                $t->span->start->column,
                $t->span->start->offset,
                $t->span->end->line,
                $t->span->end->column,
                $t->span->end->offset,
                $t->lexeme,
            ),
            $tokens,
        );
    }

    /** @return list<Token>|null the projected stream as tokens, Eof last; null when declined */
    private static function projected(string $source): ?array
    {
        $columns = (new NativeTokenStream())->columns($source);

        if ($columns === null) {
            return null;
        }

        $cursor = TokenCursor::fromColumns($columns);
        $tokens = [];

        do {
            $tokens[] = $token = $cursor->consume();
        } while ($token->kind !== TokenKind::Eof);

        return $tokens;
    }

    /** Spans compare by their positions: a parsed span and one built from positions differ under == (ADR-020). */
    private static function assertSameSpan(Span $expected, Span $actual, string $message = ''): void
    {
        $numbers = static fn(Span $span): array => [$span->start->line, $span->start->column, $span->start->offset, $span->end->line, $span->end->column, $span->end->offset];

        self::assertSame($numbers($expected), $numbers($actual), $message);
    }
}
