<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Comment;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Comments in the reprint (ADR-015) ────────────────────────────────
//
// The printer writes each attached comment on a line of its own, at the
// indentation of the construct it leads; a parameter's comments stay in
// the signature. Block comments in the doc-comment layout are realigned.

final class CommentPrintingTest extends TestCase
{
    /** @return array<string, array{string, string}> source; its printFile() */
    public static function prints(): array
    {
        return [
            'statements, members, hooks, cases and parameters' => [
                "<?php\n// a\n/** File. */\nnamespace N;\n/**\n * Class.\n */\nfinal class C\n{\n    /** @var int */\n    public int \$x = 1;\n    public int \$p {\n        // getter\n        get => 1;\n    }\n    public function m(/** @var int */ int \$a, // b\n        \$b): void\n    {\n        switch (\$a) {\n            /* one */\n            case 1:\n                break;\n        }\n    }\n}\n",
                "<?php\n\n// a\n/** File. */\nnamespace N;\n/**\n * Class.\n */\nfinal class C\n{\n    /** @var int */\n    public int \$x = 1;\n    public int \$p {\n        // getter\n        get => 1;\n    }\n    public function m(/** @var int */ int \$a, // b\n        \$b): void {\n        switch (\$a) {\n            /* one */\n            case 1:\n                break;\n        }\n    }\n}\n",
            ],
            'doc-comment layout realigned, any other kept' => [
                "<?php\nfunction f() {\n            /**\n                 * misaligned\n          */\n    \$x = 1;\n    /* keep\n          as is */\n    \$y = 2;\n    /* star\n* without blank */\n    \$z = 3;\n}\n",
                "<?php\n\nfunction f() {\n    /**\n     * misaligned\n     */\n    \$x = 1;\n    /* keep\n          as is */\n    \$y = 2;\n    /* star\n* without blank */\n    \$z = 3;\n}\n",
            ],
            'line comment in a signature at the top level' => [
                "<?php function f(// a\n\$x) {}",
                "<?php\n\nfunction f(// a\n    \$x) {\n}\n",
            ],
            'mixed block comment kept, hook attributes and two comments on a parameter' => [
                "<?php class C {\n    public int \$p {\n        /* g */ #[A] get => 1;\n    }\n    public function m(/* a */ /* b */ \$x) {\n        /* a\n   * b\n        c */\n        f();\n    }\n}\n",
                "<?php\n\nclass C\n{\n    public int \$p {\n        /* g */\n        #[A] get => 1;\n    }\n    public function m(/* a */ /* b */ \$x) {\n        /* a\n   * b\n        c */\n        f();\n    }\n}\n",
            ],
            'comments inside and after a parameter follow its default value' => [
                "<?php function f(/** a */ #[A] /** f */ int /** t */ \$x /** g */ = 1 /** h */, \$y // line\n, ...\$z /** r */) {}",
                "<?php\n\nfunction f(/** a */ /** f */ #[A] int \$x = 1 /** t */ /** g */ /** h */, \$y // line\n    , ...\$z /** r */) {\n}\n",
            ],
            'line comment after a method parameter, before its comma' => [
                "<?php class C {\n    public function m(\$y // line\n    , \$z) {}\n}\n",
                "<?php\n\nclass C\n{\n    public function m(\$y // line\n        , \$z) {\n    }\n}\n",
            ],
            'comments touching a parameter' => [
                '<?php function f(#[A]/*c*/$c/*d*/) {}',
                "<?php\n\nfunction f(/*c*/ #[A] \$c /*d*/) {\n}\n",
            ],
            'comments of a parameter with hooks precede the hook list' => [
                '<?php class C { public function __construct(public int $x /** t */ { get => 1; }) {} }',
                "<?php\n\nclass C\n{\n    public function __construct(public int \$x /** t */ {\n        get => 1;\n    }) {\n    }\n}\n",
            ],
            'comments after attribute groups lead them in the reprint' => [
                '<?php #[A] /** f */ function f() {}',
                "<?php\n\n/** f */\n#[A]\nfunction f() {\n}\n",
            ],
        ];
    }

    #[DataProvider('prints')]
    #[Test]
    public function thePrintWritesTheCommentsAndRoundTrips(string $source, string $expected): void
    {
        $tree  = self::parse($source);
        $print = (new PrettyPrinter())->printFile($tree);

        self::assertSame($expected, $print);

        $reparsed = self::parse($print);
        self::assertSame(self::texts($tree), self::texts($reparsed), 'the reprint attaches the same comments');
        self::assertSame($print, (new PrettyPrinter())->printFile($reparsed));
    }

    #[Test]
    public function printingOneStatementWritesItsComments(): void
    {
        $statement = self::parse("<?php\n// a\n\$x = 1;")->statements()[0];

        self::assertSame("// a\n\$x = 1;\n", (new PrettyPrinter())->print($statement));
    }

    private static function parse(string $source): BlockNode
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }

    /** @return list<string> every attached comment's text, blanks collapsed (the printer realigns), in tree order */
    private static function texts(Node $node): array
    {
        $texts = \array_map(static fn(Comment $comment): string => (string) \preg_replace('/\s+/', ' ', $comment->text), $node->comments());

        foreach ($node->children() as $child) {
            \array_push($texts, ...self::texts($child));
        }

        return $texts;
    }
}
