<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\PropertyHookNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PropertyHookSpanCertificationTest extends TestCase
{
    #[Test]
    public function propertyHookSpansContainStructuralChildrenDuringRecovery(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        foreach ([
            ['<?php class A { public int $x { get => }; }', true],
            ['<?php class A { public int $x { #[Attr] get => 1; } }', false],
            ['<?php class A { public int $x { set(int $value) { $this->x = $value; } } }', false],
            ['<?php class A { public int $x { get => 1; } }', false],
            ['<?php class A { public int $x { get => } }', true],
            ['<?php class A { public int $x { #[Attr] get => } }', true],
        ] as [$source, $hasErrors]) {
            $result = $parser->parse($source, $config);
            self::assertSame($hasErrors, $result->hasErrors(), $source);
            self::assertNotNull($result->ast);
            $hooks = self::assertTreeSpans($result->ast, strlen($source));
            self::assertSame(1, $hooks, $source);
        }
    }

    #[Test]
    public function modernExpressionSpansAreContainedInTheirSourceTree(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php85);

        foreach ([
            '<?php $a |> trim(...) |> strtolower(...);',
            '<?php (void) f();',
            '<?php clone($a, ["name" => "new"]);',
            '<?php const VALUE = (int) "42";',
            '<?php const F = [strlen(...)];',
        ] as $source) {
            $result = $parser->parse($source, $config);
            self::assertFalse($result->hasErrors(), $source);
            self::assertNotNull($result->ast);
            self::assertSame(0, self::assertTreeSpans($result->ast, strlen($source)));
        }
    }

    private static function assertTreeSpans(Node $root, int $sourceBytes): int
    {
        $stack = [$root];
        $hooks = 0;
        while ($stack !== []) {
            $node = array_pop($stack);
            $span = $node->span();
            self::assertGreaterThanOrEqual(0, $span->start->offset);
            self::assertGreaterThanOrEqual($span->start->offset, $span->end->offset);
            self::assertLessThanOrEqual($sourceBytes, $span->end->offset);
            if ($node instanceof PropertyHookNode) {
                ++$hooks;
            }
            foreach ($node->children() as $child) {
                self::assertGreaterThanOrEqual($span->start->offset, $child->span()->start->offset);
                self::assertLessThanOrEqual($span->end->offset, $child->span()->end->offset);
                $stack[] = $child;
            }
        }

        return $hooks;
    }
}
