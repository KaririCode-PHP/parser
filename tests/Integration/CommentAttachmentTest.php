<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Lexer\CommentBuffer;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\ValueObject\Comment;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Tests\Unit\NativeTokenStreamTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Comments in the tree (ADR-015) ───────────────────────────────────
//
// A statement, a class member, a parameter, a property hook and a switch
// case hold the comments between the token before them and their first
// token, then those between their attribute groups and the next token.
// The indexed, listed and streamed routes attach the same comments.

final class CommentAttachmentTest extends TestCase
{
    /** A function the native projection declines (the comment sits inside `yield from`): its source takes the listed route. */
    private const string DECLINED = '<?php function __declined() { yield /* inside a token */ from []; } ';

    /** @return array<string, array{string, list<string>}> source; "Kind: texts" of every commented node, in tree order */
    public static function attachments(): array
    {
        return [
            'line comment before a statement' => ["<?php\n// a\n\$x = 1;", ['Expression: // a']],
            'block comment touching the statement' => ['<?php /*a*/$x = 1;', ['Expression: /*a*/']],
            'comment touching the previous statement' => ['<?php $x = 1;/*a*/$y = 2;', ['Expression: /*a*/']],
            'several comments, in source order' => ["<?php /* a */ // b\n/** c */ \$x = 1;", ['Expression: /* a */ | // b | /** c */']],
            'hash comment' => ["<?php #\nf();", ['Expression: #']],
            'statement kinds' => [
                '<?php /* i */ if (1) { /* r */ return; } /* n */ ; /* b */ { } /* e */ echo 1;',
                ['If_: /* i */', 'Return_: /* r */', 'Nop: /* n */', 'Block: /* b */', 'Echo_: /* e */'],
            ],
            'declarations' => [
                '<?php /** n */ namespace N; /** u */ use A\B; /** k */ const K = 1; /** f */ function f() {} /** c */ class C {} /** i */ interface I {} /** t */ trait T {} /** e */ enum E {}',
                ['Namespace_: /** n */', 'Use_: /** u */', 'Const_: /** k */', 'Function_: /** f */', 'Class_: /** c */', 'Interface_: /** i */', 'Trait_: /** t */', 'Enum_: /** e */'],
            ],
            'comments around the attribute groups of a function' => ['<?php /** a */ #[A] /** b */ function f() {}', ['Function_: /** a */ | /** b */']],
            'comment touching the attribute groups' => ['<?php #[A]/*b*/function f() {}', ['Function_: /*b*/']],
            'comments around the attribute groups of a class' => ['<?php /* a */ #[A] /* b */ /* c */ final class C {}', ['Class_: /* a */ | /* b */ | /* c */']],
            'attributed closure statement' => ['<?php /* s */ #[A] /* b */ fn() => 1;', ['Expression: /* s */ | /* b */']],
            'class members, first node of a list' => [
                '<?php class C { /** p */ public $a, $b; /** k */ const X = 1, Y = 2; /** m */ public function m() {} /** u */ use T; }',
                ['Property: /** p */', 'ClassConstant: /** k */', 'Method: /** m */', 'TraitUse: /** u */'],
            ],
            'comment touching a member' => ['<?php class C {/*p*/public $a;}', ['Property: /*p*/']],
            'comments around the attribute groups of a member' => ['<?php class C { /* a */ #[A] /* b */ /* c */ public function m() {} }', ['Method: /* a */ | /* b */ | /* c */']],
            'comment touching the attribute groups of a member' => ['<?php class C { #[A]/*b*/public $x; }', ['Property: /*b*/']],
            'enum cases' => ['<?php enum E { /** c */ case A; #[X] /** d */ case B; }', ['EnumCase: /** c */', 'EnumCase: /** d */']],
            'comment before a stray semicolon in a class body' => ['<?php class C { /* c */ ; public $x; }', []],
            'parameters' => [
                "<?php function f(/** @var int */ int \$a, // b\n \$b, #[A] /* c */ \$c, /*d*/\$d) {}",
                ['Param: /** @var int */', 'Param: // b', 'Param: /* c */', 'Param: /*d*/'],
            ],
            'promoted property' => ['<?php class C { public function __construct(/** @var list<int> */ public array $ids) {} }', ['Param: /** @var list<int> */']],
            'comment touching the attribute groups of a parameter' => ['<?php function f(/* a */ #[A]/*c*/$c) {}', ['Param: /* a */ | /*c*/']],
            'closure parameter' => ['<?php $f = function (/* a */ $a) {};', ['Param: /* a */']],
            'comments between the parts of a parameter and after it' => [
                '<?php function f(/* a */ #[A] /* b */ #[B(/* in */ 1)] /* c */ int /* t */ & /* r */ ...$x /* g */, $y /* h */ = /* d */ [/* e */ 1] /* i */, $z) {}',
                ['Param: /* a */ | /* b */ | /* c */ | /* t */ | /* r */ | /* g */', 'Param: /* h */ | /* d */ | /* i */'],
            ],
            'comments of a promoted parameter with hooks' => [
                '<?php class C { function __construct(public int $x /* t */ { /* g */ get => 1; } /* u */, $y) {} }',
                ['Param: /* t */', 'PropertyHook: /* g */'],
            ],
            'comment after the last parameter' => ['<?php function f($x /* b */) {}', ['Param: /* b */']],
            'comment after a trailing comma' => ['<?php function f($x, /* c */) {}', []],
            'comment between the function name and its parameters' => ['<?php function f /* x */ ($p) {}', []],
            'property hooks' => ['<?php class C { public int $p { /** g */ get => 1; /* a */ #[A] /* s */ set { } } }', ['PropertyHook: /** g */', 'PropertyHook: /* a */ | /* s */']],
            'comment touching a hook' => ['<?php class C { public int $p {/*g*/get => 1;} }', ['PropertyHook: /*g*/']],
            'comment touching the attribute groups of a hook' => ['<?php class C { public int $p { #[A]/*g*/get => 1; } }', ['PropertyHook: /*g*/']],
            'switch cases' => ['<?php switch ($x) { /* a */ case 1: f(); /* b */ default: }', ['SwitchCase: /* a */', 'SwitchCase: /* b */']],
            'comment touching a case' => ['<?php switch ($x) {/*a*/case 1:}', ['SwitchCase: /*a*/']],
            'body of do-while' => ['<?php do /* b */ f(); while (0);', ['Expression: /* b */']],
            'crlf line comment' => ["<?php\r\n// a\r\n\$x = 1;", ['Expression: // a']],
            'carriage return ends a line comment' => ["<?php // a\rf();", ['Expression: // a']],
            'inside expressions' => ['<?php f(/* a */ $x, [/* b */ 1]); $y = /* c */ 2;', []],
            'after the last statement' => ['<?php f(); /* t */', []],
            'at the end of a block' => ['<?php function f() { g(); /* t */ }', []],
            'inside interpolation' => ['<?php $s = "{$a /* c */}";', []],
            'before a close tag' => ['<?php f(); /* c */ ?>', []],
            'after the first token of a statement' => ['<?php f /* x */ ();', []],
            'between the last two tokens of a statement' => ['<?php f() /* x */; g();', []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('attachments')]
    #[Test]
    public function commentsAttachToTheConstructsTheyPrecede(string $source, array $expected): void
    {
        $indexed  = self::parse($source);
        $streamed = self::parse($source, new ResourceLimits());

        self::assertSame($expected, self::attached($indexed));
        self::assertSame(CanonicalTree::of($indexed), CanonicalTree::of($streamed), 'streamed route');
        self::assertSame($expected, self::attached(self::parse(self::DECLINED . \substr($source, 5))), 'listed route');
    }

    #[Test]
    public function theDeclinedPrefixTakesTheListedRoute(): void
    {
        self::assertNull((new NativeTokenStream())->columns(self::DECLINED));
        self::assertSame([], self::attached(self::parse(self::DECLINED)));
    }

    /** @return array<string, array{string, ?string}> source; text of the doc comment of the function */
    public static function docComments(): array
    {
        return [
            'the only doc comment' => ['<?php /** a */ function f() {}', '/** a */'],
            'a doc comment, then others' => ["<?php /** a */ /* b */ // c\nfunction f() {}", '/** a */'],
            'the last of two doc comments' => ['<?php /** a */ /** b */ function f() {}', '/** b */'],
            'after the attribute groups' => ['<?php /** a */ #[A] /** b */ function f() {}', '/** b */'],
            'no doc comment' => ["<?php /* a */ /***/ // c\nfunction f() {}", null],
            'no comment' => ['<?php function f() {}', null],
        ];
    }

    #[DataProvider('docComments')]
    #[Test]
    public function theDocCommentIsTheLastDocCommentAttached(string $source, ?string $doc): void
    {
        $function = self::parse($source)->statements()[0];

        self::assertInstanceOf(FunctionNode::class, $function);
        self::assertSame($doc, $function->docComment()?->text);
    }

    #[Test]
    public function commentsBuildsTheParserEntriesAndKeepsCommentValues(): void
    {
        $comment = new Comment(text: '// c', line: 1, column: 0, offset: 0);
        $node    = new VariableNode('x', Span::zero());

        self::assertSame([], $node->comments());
        self::assertSame([], $node->withAttribute('comments', 'not a list')->comments());
        self::assertSame([$comment], $node->withAttribute('comments', ['not a comment', $comment])->comments());
        self::assertNull($node->withAttribute('comments', ['not a comment'])->docComment());
        self::assertEquals(
            [new Comment(text: '/** d */', line: 2, column: 4, offset: 10), $comment],
            $node->withAttribute('comments', [[10, '/** d */', 2, 4], $comment])->comments(),
        );
        self::assertEquals(
            [$comment, new Comment(text: '/** d */', line: 2, column: 4, offset: 10)],
            $node->withAttribute('comments', [$comment, [10, '/** d */', 2, 4]])->comments(),
        );
        self::assertSame([], $node->withAttribute('comments', [['10', '/** d */', 2, 4], [10, 7, 2, 4], [10, '/** d */', '2', 4], [10, '/** d */', 2, null], [10, '/** d */', 2]])->comments(), 'an entry of another shape is skipped');
    }

    #[Test]
    public function aSourceWithoutCommentsBuildsNoCommentAttribute(): void
    {
        $source = '<?php #[A] function f(#[B] int $a, $b) { switch ($a) { case 1: return; default: } }'
            . ' #[C] class C { #[D] public int $p { #[E] get => 1; set { } } public function m($x) {} use T; const X = 1, Y = 2; }'
            . ' enum E { case A; } ; { } do f(); while (0); #[F] fn() => 1;';

        foreach ([self::parse($source), self::parse($source, new ResourceLimits()), self::parse(self::DECLINED . \substr($source, 5))] as $ast) {
            self::assertSame([], self::withCommentAttribute($ast));
        }
    }

    #[Test]
    public function commentsHoldTheirSpansOnEveryRoute(): void
    {
        $source   = "<?php\n  /* a\r\n b */ f();\n\t// c\nf();";
        $expected = [
            new Span(new Position(line: 2, column: 2, offset: 8), new Position(line: 3, column: 5, offset: 19)),
            new Span(new Position(line: 4, column: 1, offset: 26), new Position(line: 4, column: 5, offset: 30)),
        ];

        foreach (['indexed' => self::parse($source), 'streamed' => self::parse($source, new ResourceLimits()), 'listed' => self::parse(self::DECLINED . "\n  /* a\r\n b */ f();\n\t// c\nf();")] as $route => $ast) {
            $spans = [];

            foreach ($ast->statements() as $statement) {
                foreach ($statement->comments() as $comment) {
                    $spans[] = $comment->span();
                }
            }

            if ($route === 'listed') {
                $spans = \array_map(static fn(Span $span): Span => self::shift($span, \strlen(self::DECLINED) - 5), $spans);
            }

            self::assertEquals($expected, $spans, $route);
        }
    }

    #[Test]
    public function inlineCommentsShareAByteLineStartUntilTheNextLine(): void
    {
        $source = "<?php /* é */ /* B\r\n */ /* C */ /** D */ f();";
        self::assertNotNull((new NativeTokenStream())->columns($source));

        $comments = self::parse($source)->statements()[0]->comments();
        self::assertSame([1, 1, 2, 2], array_column($comments, 'line'));
        self::assertSame([6, 15, 4, 12], array_column($comments, 'column'));
        self::assertEquals(self::parse($source, new ResourceLimits())->statements()[0]->comments(), $comments);
    }

    // ── One comment, once ────────────────────────────────────────────────

    #[Test]
    public function tooManyTokensForTheIndexedRouteRelexesTheComments(): void
    {
        self::assertSame(['Function_: /** d */'], self::attached(self::parse('<?php /** d */ function f() {}' . \str_repeat(';', 17000))));
    }

    #[Test]
    public function aLexicalErrorOnTheListedRouteRelexesTheComments(): void
    {
        self::assertSame(['Function_: /** d */'], self::attached(self::parse('<?php /** d */ function f() {} /* open')));
    }

    #[Test]
    public function aParseStartsWithNoCommentOfTheParseBefore(): void
    {
        $parser = new PhpParser();
        $parser->parse('<?php f(); /* trailing, never attached */', new ParseConfig(bind: false, typeCheck: false));

        // Past the end of the comment the first parse left: a buffer kept
        // from it would hand that comment to the statement.
        $result = $parser->parse('<?php' . \str_repeat(' ', 40) . 'g();', new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));

        self::assertInstanceOf(BlockNode::class, $result->ast);
        self::assertSame([], self::attached($result->ast));
    }

    /** @return array<string, array{string}> */
    public static function projectedSources(): array
    {
        $sources = [
            // `A` and `\` become one row: the comments after it move down,
            // the comment before it stays.
            'comment after a merged name' => ['<?php A\\\\B; /* c */ f();'],
            'comments around a merged name' => ['<?php /* c */ A\\\\B; /* d */ f(); /* e */ g();'],
        ];

        foreach (NativeTokenStreamTest::sources() as $name => [$source, $accepted]) {
            if ($accepted) {
                $sources[$name] = [$source];
            }
        }

        return $sources;
    }

    #[DataProvider('projectedSources')]
    #[Test]
    public function theProjectionKeysTheCommentsAsTheLexerConsumerDoes(string $source): void
    {
        $native = new CommentBuffer();
        self::assertNotNull((new NativeTokenStream())->columns(source: $source, comments: $native));

        $lexed = new CommentBuffer();
        $index = 0;

        foreach ((new PhpLexer())->tokens(source: $source, comments: $lexed) as $token) {
            if ($lexed->pending !== []) {
                $lexed->attachPending($index);
            }

            ++$index;
        }

        self::assertSame($lexed->byToken, $native->byToken);
    }

    #[Test]
    public function aDeclinedProjectionLoadsNoComment(): void
    {
        $buffer = new CommentBuffer();

        self::assertNull((new NativeTokenStream())->columns(source: '<?php /* a */ $a->#[b];', comments: $buffer));
        self::assertSame([], $buffer->byToken);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private static function parse(string $source, ?ResourceLimits $limits = null): BlockNode
    {
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: $limits))->ast;
        self::assertInstanceOf(BlockNode::class, $ast);

        return $ast;
    }

    /** @return list<string> */
    private static function attached(Node $node): array
    {
        $texts = \array_map(static fn(Comment $comment): string => $comment->text, $node->comments());
        $out   = $texts === [] ? [] : [$node->kind()->name . ': ' . \implode(' | ', $texts)];

        foreach ($node->children() as $child) {
            \array_push($out, ...self::attached($child));
        }

        return $out;
    }

    /** @return list<string> kinds of the nodes holding a `comments` attribute */
    private static function withCommentAttribute(Node $node): array
    {
        $out = $node->attribute('comments') === null ? [] : [$node->kind()->name];

        foreach ($node->children() as $child) {
            \array_push($out, ...self::withCommentAttribute($child));
        }

        return $out;
    }

    private static function shift(Span $span, int $bytes): Span
    {
        $line = static fn(Position $p): Position => new Position(line: $p->line, column: $p->line === 1 ? $p->column - $bytes : $p->column, offset: $p->offset - $bytes);

        return new Span($line($span->start), $line($span->end));
    }
}
