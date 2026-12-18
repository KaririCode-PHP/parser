<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TraitAliasNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\EchoNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchCaseNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchNode;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrinterBoundaryCertificationTest extends TestCase
{
    #[Test]
    public function standaloneBlockAndDeclareKeepStatementBoundaries(): void
    {
        $span = Span::zero();
        $value = new NameNode('VALUE', $span);
        $echo = new EchoNode([$value], $span);
        $printer = new PrettyPrinter();
        self::assertSame("{\n    echo VALUE;\n}\n", $printer->print(new BlockNode([$echo], $span)));
        $declare = new DeclareNode(['ticks' => $value], [$echo], $span, true);
        self::assertSame("declare(ticks = VALUE) {\n    echo VALUE;\n}\n", $printer->print($declare));
        self::assertSame("echo VALUE;\n", $printer->print($echo));
    }

    #[Test]
    public function switchClosingBraceMatchesNestingDepth(): void
    {
        $span = Span::zero();
        $value = new NameNode('VALUE', $span);
        $case = new SwitchCaseNode(null, [new EchoNode([$value], $span)], $span);
        $switch = new SwitchNode($value, [$case], $span);
        $printer = new PrettyPrinter();
        self::assertSame("switch (VALUE) {\n    default:\n        echo VALUE;\n}\n", $printer->print($switch));
        self::assertSame("{\n    switch (VALUE) {\n        default:\n            echo VALUE;\n    }\n}\n", $printer->print(new BlockNode([$switch], $span)));
    }

    #[Test]
    public function singleFunctionImportGroupRetainsItsKind(): void
    {
        $span = Span::zero();
        $group = new UseGroupNode('', [new UseNode('Vendor\\f', 'alias', 'function', $span)], $span);
        self::assertSame("use function Vendor\\f as alias;\n", (new PrettyPrinter())->print($group));
    }

    #[Test]
    public function traitAliasWithoutModifierDoesNotInventVisibility(): void
    {
        $span = Span::zero();
        $alias = new TraitAliasNode(new NameNode('T', $span), 'method', null, false, 'renamed', $span);
        self::assertSame("T::method as renamed;\n", (new PrettyPrinter())->print($alias));
    }
}
