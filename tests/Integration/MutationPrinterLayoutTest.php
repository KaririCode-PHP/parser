<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PrettyPrinter layout away from depth one: every line indented four spaces
 * a level, at depth zero and at depth two; attributes inline on closures and
 * anonymous classes, on their own line on members; dereference chains without
 * parentheses; prefix operands of recovered trees as parsed; and operators the
 * printer has no symbol for.
 */
final class MutationPrinterLayoutTest extends TestCase
{
    #[Test]
    public function catchAndFinallyAlignWithTheirTry(): void
    {
        $source = <<<'PHP'
            <?php
            try { a(); } catch (E $e) { b(); } finally { c(); }
            function f() { if ($x) { try { a(); } catch (E $e) { b(); } finally { c(); } } }
            PHP;

        self::assertSame(
            "<?php\n\ntry {\n    a();\n}\ncatch (E \$e) {\n    b();\n}\nfinally {\n    c();\n}\n"
            . "function f() {\n    if (\$x) {\n        try {\n            a();\n        }\n        catch (E \$e) {\n"
            . "            b();\n        }\n        finally {\n            c();\n        }\n    }\n}\n",
            self::printed($source),
        );
    }

    #[Test]
    public function aBracedNamespaceEndsItsLine(): void
    {
        self::assertSame(
            "<?php\n\nnamespace A {\n    f();\n}\nnamespace {\n    g();\n}\n",
            self::printed("<?php\nnamespace A { f(); }\nnamespace { g(); }"),
        );
    }

    #[Test]
    public function aUseStatementRecoveredWithoutNamesPrintsAsParsed(): void
    {
        // `use ;` recovers to a use statement with no names: no type to read from a first name.
        self::assertSame("<?php\n\nuse ;\n", self::printed('<?php use ;', errors: true));
    }

    #[Test]
    public function membersOfANestedClassAreIndentedOneLevelBelowIt(): void
    {
        $source = '<?php function f() { class C { #[A] public $x; #[B] public function m() {} } return new #[D] class { public $y; }; }';

        self::assertSame(
            "<?php\n\nfunction f() {\n    class C\n    {\n        #[A]\n        public \$x;\n        #[B]\n"
            . "        public function m() {\n        }\n    }\n    return new #[D] class()\n    {\n        public \$y;\n    };\n}\n",
            self::printed($source),
        );
    }

    #[Test]
    public function hooksCloseAtTheDepthOfTheirProperty(): void
    {
        self::assertSame(
            "<?php\n\nnamespace N {\n    class C\n    {\n        public int \$x {\n            get => 1;\n        }\n    }\n}\n",
            self::printed('<?php namespace N { class C { public int $x { get => 1; } } }'),
        );
    }

    #[Test]
    public function hookHeadsPrintAsWritten(): void
    {
        // Names other than get and set, parameter lists a hook may not have
        // and empty hook lists are errors the tree keeps: printed as written,
        // they stay errors, the same ones.
        $source  = '<?php class C { public $p { GET() => 1; &foo => 2; Set($v) {} } public $q {} function __construct(public $r {}) {} }';
        $printed = self::printed($source, errors: true);

        self::assertSame(
            "<?php\n\nclass C\n{\n    public \$p {\n        GET() => 1;\n        &foo => 2;\n        Set(\$v) {\n        }\n    }\n"
            . "    public \$q {}\n    function __construct(public \$r {}) {\n    }\n}\n",
            $printed,
        );
        self::assertSame($printed, self::printed($printed, errors: true));
    }

    #[Test]
    public function closureAttributesStayOnTheirLine(): void
    {
        self::assertSame(
            "<?php\n\n\$f = #[A] fn() => 1;\n\$g = #[B] static function () {\n};\n",
            self::printed('<?php $f = #[A] fn() => 1; $g = #[B] static function () {};'),
        );
    }

    #[Test]
    public function dereferenceChainsNeedNoParentheses(): void
    {
        self::assertSame(
            "<?php\n\n\$a->b()->c();\n\$a->b()();\n\$a->b()::c();\n\$a->b()[0];\n\$a->b()->c;\n",
            self::printed('<?php $a->b()->c(); $a->b()(); $a->b()::c(); $a->b()[0]; $a->b()->c;'),
        );
    }

    #[Test]
    public function recoveredPrefixOperandsPrintAsParsed(): void
    {
        // Only a recovered tree gives ++, -- or & an operand other than a
        // variable; its parentheses are printed once, as for any operand.
        $printed = self::printed('<?php ++(1 + 2); --(1 + 2); $b = &(int)$c;', errors: true);

        self::assertSame("<?php\n\n++(1 + 2);\n--(1 + 2);\n\$b = &(int)\$c;\n", $printed);
        self::assertSame($printed, self::printed($printed, errors: true));
    }

    #[Test]
    public function anOperatorWithoutASymbolIsUnprintable(): void
    {
        $span   = Span::zero();
        $unary  = new UnaryNode(TokenKind::Semicolon, new VariableNode('$a', $span), true, $span);
        $binary = new BinaryNode(TokenKind::Semicolon, new VariableNode('$a', $span), new VariableNode('$b', $span), $span);

        self::assertSame('/* ? */$a', (new PrettyPrinter())->print($unary));
        self::assertSame('($a /* ? */ $b)', (new PrettyPrinter())->print($binary));

        foreach ([$unary, $binary] as $node) {
            try {
                (new PrettyPrinter(strict: true))->print($node);
                self::fail('A strict printer prints no placeholder.');
            } catch (ConfigurationException $e) {
                self::assertStringContainsString('cannot safely print node', $e->getMessage());
            }
        }
    }

    private static function printed(string $source, bool $errors = false): string
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame($errors, $result->hasErrors(), $source);
        self::assertInstanceOf(Node::class, $result->ast);

        return (new PrettyPrinter())->printFile($result->ast);
    }
}
