<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\Span;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Spans around parentheses (ADR-001 amendment) ─────────────────────
//
// A parenthesized expression keeps its own span; a node built on it covers
// the parentheses, as nikic/php-parser positions it, so the source a span
// slices is the whole node. tools/quality/php86-review.php ast compares the
// spans of 1,487,790 nodes of the conformance corpus with nikic's.

final class ParenthesizedSpanTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> a statement, and the source each node of it spans, outermost first */
    public static function sources(): array
    {
        return [
            'method call on a parenthesized receiver' => ['(new A)->m();', ['(new A)->m()', '(new A)->m()', 'new A', 'A']],
            'binary operation on a parenthesized operand' => ['($a + $b) * $c;', ['($a + $b) * $c', '($a + $b) * $c', '$a + $b', '$a', '$b', '$c']],
            'pipe into a parenthesized call' => ['$x |> (f(...));', ['$x |> (f(...))', '$x |> (f(...))', '$x', 'f(...)', 'f', '...']],
            'parenthesized expression alone' => ['($a);', ['($a)', '$a']],
            'nested parentheses' => ['(($a))->b;', ['(($a))->b', '(($a))->b', '$a']],
            'assignment of a parenthesized value' => ['$y = ($a);', ['$y = ($a)', '$y = ($a)', '$y', '$a']],
            'new of a parenthesized class' => ['$z = new (f());', ['$z = new (f())', '$z = new (f())', '$z', 'new (f())', 'f()', 'f']],
            'ternary with a parenthesized branch' => ['$t = $a ? $b : ($c);', ['$t = $a ? $b : ($c)', '$t = $a ? $b : ($c)', '$t', '$a ? $b : ($c)', '$a', '$b', '$c']],
            'unary, cast, print and spread' => ['f(-($a), (int) ($b), print ($c), ...($d));', ['f(-($a), (int) ($b), print ($c), ...($d))', 'f(-($a), (int) ($b), print ($c), ...($d))', 'f', '-($a)', '$a', '(int) ($b)', '$b', 'print ($c)', '$c', '...($d)', '$d']],
            'array item, named argument and arrow function' => ['f([($a)], x: ($b), y: fn() => ($c));', ['f([($a)], x: ($b), y: fn() => ($c))', 'f([($a)], x: ($b), y: fn() => ($c))', 'f', '[($a)]', '($a)', '$a', 'x: ($b)', '$b', 'y: fn() => ($c)', 'fn() => ($c)', '$c']],
            'DNF type' => ['function g(): null|(A&B) {}', ['function g(): null|(A&B) {}', 'null|(A&B)', 'null', 'A&B', 'A', 'B', '{}']],
            'dollar-brace interpolation' => ['"${a[1]}";', ['"${a[1]}"', '"${a[1]}"', '${a[1]}', 'a', '1']],
            'dollar-brace name' => ['"${a}";', ['"${a}"', '"${a}"', '${a}']],
            'dollar-brace expression' => ['"${$b}";', ['"${$b}"', '"${$b}"', '${$b}', '$b']],
            'parentheses on both sides' => ['($a) + ($b);', ['($a) + ($b)', '($a) + ($b)', '$a', '$b']],
            'clone of a parenthesized operand' => ['$c = clone ($o);', ['$c = clone ($o)', '$c = clone ($o)', '$c', 'clone ($o)', '$o']],
            'clone with a tail' => ['$c = clone ($o)->p;', ['$c = clone ($o)->p', '$c = clone ($o)->p', '$c', 'clone ($o)->p', '($o)->p', '$o']],
            'include of a parenthesized path' => ['include ($a);', ['include ($a)', 'include ($a)', '$a']],
            'yield from a parenthesized operand' => ['function g() { yield from ($a); }', ['function g() { yield from ($a); }', '{ yield from ($a); }', 'yield from ($a)', 'yield from ($a)', '$a']],
            'match arm with a parenthesized body' => ['$m = match ($x) { 1 => ($a) };', ['$m = match ($x) { 1 => ($a) }', '$m = match ($x) { 1 => ($a) }', '$m', 'match ($x) { 1 => ($a) }', '$x', '1 => ($a)', '1', '$a']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('sources')]
    #[Test]
    public function aNodeCoversTheParenthesesOfItsOperands(string $statement, array $expected): void
    {
        $source = '<?php ' . $statement;
        $ast    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);
        $texts = [];

        foreach ($ast->children() as $node) {
            self::walk(node: $node, source: $source, texts: $texts);
        }

        self::assertSame($expected, $texts);
    }

    /**
     * The streamed route (a resource budget) asks each operand for its
     * extent() where the indexed route reads the token it starts at.
     *
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    #[Test]
    public function theStreamedRouteSpansTheSame(string $statement, array $expected): void
    {
        $source = '<?php ' . $statement;
        $ast    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()))->ast;
        self::assertNotNull($ast);
        $texts = [];

        foreach ($ast->children() as $node) {
            self::walk(node: $node, source: $source, texts: $texts);
        }

        self::assertSame($expected, $texts);
    }

    #[Test]
    public function theParenthesesGoWithTheNodeTheyEnclose(): void
    {
        $source = '<?php $y = ( ($a) );';
        $ast    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);
        $assign = $ast->children()[0]->children()[0];
        $value  = $assign->children()[1];

        self::assertTrue($value->attribute('parenthesized'));
        self::assertSame('$a', self::text(source: $source, span: $value->span()));
        self::assertSame('( ($a) )', self::text(source: $source, span: $value->extent()), 'the outermost parentheses');
        self::assertSame('$y', self::text(source: $source, span: $assign->children()[0]->extent()), 'no parentheses, its own span');
    }

    /**
     * The spans of the corpus families the review compares, on these sources, are nikic's.
     *
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    #[Test]
    public function theSpansAreNikics(string $statement, array $expected): void
    {
        $source = '<?php ' . $statement;
        $ast    = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);
        $theirs = [];

        foreach ((new NodeFinder())->findInstanceOf((new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [], \PhpParser\Node\Expr::class) as $node) {
            $theirs[] = $node->getStartFilePos() . '-' . ($node->getEndFilePos() + 1);
        }

        $ours = [];
        $stack = [$ast];

        while ($stack !== []) {
            $node = \array_pop($stack);

            if ($node instanceof \KaririCode\Parser\Core\AST\Expr\MethodCallNode || $node instanceof \KaririCode\Parser\Core\AST\Expr\BinaryNode
                || $node instanceof \KaririCode\Parser\Core\AST\Expr\AssignNode || $node instanceof \KaririCode\Parser\Core\AST\Expr\TernaryNode
                || $node instanceof \KaririCode\Parser\Core\AST\Expr\FunctionCallNode || $node instanceof \KaririCode\Parser\Core\AST\Expr\PropertyAccessNode
                || $node instanceof \KaririCode\Parser\Core\AST\Expr\VariableNode || $node instanceof \KaririCode\Parser\Core\AST\Expr\ArrayAccessNode) {
                $ours[] = $node->span()->start->offset . '-' . $node->span()->end->offset;
            }

            foreach ($node->children() as $child) {
                $stack[] = $child;
            }
        }

        foreach ($ours as $span) {
            self::assertContains($span, $theirs, $statement);
        }
    }

    /** @param list<string> $texts */
    private static function walk(Node $node, string $source, array &$texts): void
    {
        $texts[] = self::text(source: $source, span: $node->span());

        foreach ($node->children() as $child) {
            self::walk(node: $child, source: $source, texts: $texts);
        }
    }

    private static function text(string $source, Span $span): string
    {
        return \substr(string: $source, offset: $span->start->offset, length: $span->end->offset - $span->start->offset);
    }
}
