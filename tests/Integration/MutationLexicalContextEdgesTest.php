<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * LexicalContextBuilder's limits at their exact values (64 levels, 8,192
 * nodes) from each place a tree starts, the scopes that get no sites, and
 * an import it cannot add.
 */
final class MutationLexicalContextEdgesTest extends TestCase
{
    /** @return array<string, array{string, int}> the deepest `!` chain that still builds */
    public static function depths(): array
    {
        return [
            'a statement'      => ['$x = %s true;', 61],
            'a class constant' => ['class C { const X = %s true; }', 61],
            'a function body'  => ['function f() { $x = %s true; }', 59],
        ];
    }

    #[DataProvider('depths')]
    #[Test]
    public function theDepthLimitIsExactWhereverATreeStarts(string $template, int $deepest): void
    {
        self::assertNotNull(LexicalContextIndex::fromBlock(self::block(\sprintf($template, \str_repeat('!', $deepest)))));
        self::assertNull(LexicalContextIndex::fromBlock(self::block(\sprintf($template, \str_repeat('!', $deepest + 1)))));
    }

    #[Test]
    public function theNodeLimitIsExact(): void
    {
        // The block and two nodes a statement: 4,095 statements are 8,191 sites.
        self::assertNotNull(LexicalContextIndex::fromBlock(self::block(\str_repeat('$a; ', 4095))));
        self::assertNull(LexicalContextIndex::fromBlock(self::block(\str_repeat('$a; ', 4096))));
    }

    #[Test]
    public function anImportThatCannotBeAddedEndsTheIndex(): void
    {
        // The group's first name is taken; the index stops at it.
        self::assertNull(LexicalContextIndex::fromBlock(self::block('use A\B; use C\{B, D};')));
    }

    /** @return array<string, array{string}> a scope holding the name Y, then $x after it */
    public static function scopes(): array
    {
        return [
            'a closure'                   => ['f(function () { Y; }, $x);'],
            'an arrow function'           => ['f(fn () => Y, $x);'],
            'an anonymous class'          => ['f(new class { public $p = Y; }, $x);'],
            'a class in a function'       => ['function g() { class N { const C = Y; } $x; }'],
            'an interface in a function'  => ['function g() { interface I { const C = Y; } $x; }'],
            'a function in a function'    => ['function g() { function h() { Y; } $x; }'],
            'a trait'                     => ['trait T { const C = Y; } $x;'],
            'an enum'                     => ['enum E { const C = Y; } $x;'],
        ];
    }

    #[DataProvider('scopes')]
    #[Test]
    public function nestedScopesGetNoSitesAndWhatFollowsDoes(string $source): void
    {
        $block = self::block($source);
        $index = LexicalContextIndex::fromBlock($block);
        self::assertNotNull($index);

        $inner = self::find($block, static fn(Node $node): bool => $node instanceof NameNode && $node->name() === 'Y');
        $after = self::find($block, static fn(Node $node): bool => $node instanceof VariableNode && $node->name() === '$x');
        self::assertNotNull($inner);
        self::assertNotNull($after);
        self::assertNull($index->scopeOf($inner));
        self::assertNotNull($index->scopeOf($after));
    }

    private static function block(string $code): BlockNode
    {
        $result = (new PhpParser())->parse('<?php ' . $code, new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());
        self::assertInstanceOf(BlockNode::class, $result->ast);

        return $result->ast;
    }

    /** @param \Closure(Node): bool $match */
    private static function find(Node $node, \Closure $match): ?Node
    {
        if ($match($node)) {
            return $node;
        }

        foreach ($node->children() as $child) {
            $found = self::find($child, $match);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
