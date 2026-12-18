<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\NodeTraverser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Cross-cutting AST invariant: every structural Node-valued field (including
 * nested arrays) must appear in children(), with the same object identity and
 * multiplicity. Ordinary semantic annotations are intentionally excluded.
 */
final class AstStructuralInvariantTest extends TestCase
{
    private const string ATTRIBUTED = '<?php $f = #[A(1)] function (): int { return 1; }; $g = #[A(2)] fn(): int => 2; class C { public int $x { #[A(3)] get => 1; } }';

    #[Test]
    public function structuralFieldsAreExposedByTheConstructCorpus(): void
    {
        $source = file_get_contents(__DIR__ . '/../Fixture/constructs.php');
        self::assertIsString($source);
        $this->assertTree(self::parse($source));
    }

    #[Test]
    public function structuralFieldsAreExposedByModernAndRecoveredTrees(): void
    {
        foreach ([
            self::ATTRIBUTED,
            '<?php $x |> trim(...); (void) f(); clone($x, []); class C { function __construct(final int $x) {} }',
            '<?php const F = static function ($x): int { return $x; }; const G = strlen(...);',
            '<?php [$a, , $b] = $values; echo ;',
        ] as $source) {
            $result = (new PhpParser())->parse($source);
            self::assertNotNull($result->ast);
            $this->assertTree($result->ast);
        }
    }

    #[Test]
    public function syntaxAttributesSurviveTraversalAndPrinting(): void
    {
        $original = self::parse(self::ATTRIBUTED);
        $visitor = new class implements NodeVisitor {
            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                return $node instanceof AttributeGroupNode ? $node->withAttribute('visited', true) : null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                return null;
            }
        };
        $changed = (new NodeTraverser())->addVisitor($visitor)->traverse($original);
        $this->assertTree($changed);
        $before = self::collectAttributeGroups($original);
        $after = self::collectAttributeGroups($changed);
        self::assertCount(3, $before);
        self::assertCount(3, $after);

        foreach ($before as $i => $group) {
            self::assertNull($group->attribute('visited'));
            self::assertTrue($after[$i]->attribute('visited'));
            self::assertNotSame($group, $after[$i]);
        }

        $printed = (new PrettyPrinter(strict: true))->printFile($changed);
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);
        self::assertSame($dumper->dump($oracle->parse(self::ATTRIBUTED) ?? []), $dumper->dump($oracle->parse($printed) ?? []));
    }

    #[Test]
    public function arbitraryNodeValuedAnnotationsAreNotStructuralChildren(): void
    {
        $root = self::parse('<?php echo 1;');
        $annotated = $root->withAttribute('analysisReference', $root->children()[0]);
        self::assertSame($root->children(), $annotated->children());
        $this->assertTree($annotated);
    }

    #[Test]
    public function everyConcreteAstClassHasStructuralCoverage(): void
    {
        $source = file_get_contents(__DIR__ . '/../Fixture/constructs.php');
        self::assertIsString($source);
        $covered = $this->assertTree(self::parse($source));

        foreach ([
            self::ATTRIBUTED,
            '<?php ; while (false);',
            '<?php echo ;',
            '<?php $x |> trim(...); (void) f(); clone($x, []);',
            '<?php const F = static function ($x): int { return $x; }; const G = strlen(...);',
            '<?php echo ${$prefix . $suffix};',
            "<?php echo 1; __halt_compiler(); data <?php \x00",
        ] as $snippet) {
            $result = (new PhpParser())->parse($snippet);
            self::assertNotNull($result->ast);
            $covered += $this->assertTree($result->ast);
        }

        $partial = (new PhpParser())->parse(
            '<?php f(?, 1, ...); $obj->{$method}(b: ?, a: 1); C::f(?, 2);',
            new ParseConfig(targetVersion: PhpVersion::Php86),
        );
        self::assertFalse($partial->hasErrors());
        self::assertNotNull($partial->ast);
        $covered += $this->assertTree($partial->ast);

        $expected = self::concreteAstClasses();
        self::assertNotEmpty($expected);
        $missing = array_diff_key($expected, $covered);
        self::assertSame([], array_keys($missing), 'Concrete AST classes missing from the structural corpus');
    }

    /** @return array<class-string<Node>, true> */
    private static function concreteAstClasses(): array
    {
        $root = dirname(__DIR__, 2) . '/src/Core/AST';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $classes = [];

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $name = 'KaririCode\\Parser\\Core\\AST\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            if (!class_exists($name) || !is_a($name, Node::class, true)) {
                continue;
            }

            if (!(new \ReflectionClass($name))->isAbstract()) {
                $classes[$name] = true;
            }
        }

        ksort($classes);

        return $classes;
    }

    /** @return array<class-string<Node>, true> */
    private function assertTree(Node $root): array
    {
        $covered = [];
        $pending = [$root];
        /** @var \SplObjectStorage<Node, null> $seen */
        $seen = new \SplObjectStorage();

        while ($pending !== []) {
            $node = array_pop($pending);
            self::assertInstanceOf(Node::class, $node);
            if ($seen->offsetExists($node)) {
                continue;
            }
            $seen->offsetSet($node, null);
            $covered[$node::class] = true;
            $expected = self::structuralIds($node);
            $children = $node->children();
            self::assertTrue(array_is_list($children), $node::class);
            $actual = [];

            foreach ($children as $child) {
                self::assertInstanceOf(Node::class, $child);
                self::assertNotSame($node, $child, $node::class);
                $actual[] = spl_object_id($child);
                $pending[] = $child;
            }

            sort($expected);
            sort($actual);
            self::assertSame($expected, $actual, 'Structural child mismatch in ' . $node::class . ' at offset ' . $node->span()->start->offset);
        }

        return $covered;
    }

    /** @return list<int> */
    private static function structuralIds(Node $node): array
    {
        $ids = [];

        foreach ((new \ReflectionObject($node))->getProperties() as $property) {
            if ($property->isStatic() || $property->getDeclaringClass()->getName() === Node::class || !$property->isInitialized($node)) {
                continue;
            }

            self::collectIds($property->getValue($node), $ids);
        }

        self::collectIds($node->syntaxAttributeGroups(), $ids);

        return $ids;
    }

    /** @param list<int> $ids */
    private static function collectIds(mixed $value, array &$ids): void
    {
        if ($value instanceof Node) {
            $ids[] = spl_object_id($value);
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::collectIds($item, $ids);
            }
        }
    }

    /** @return list<AttributeGroupNode> */
    private static function collectAttributeGroups(Node $node): array
    {
        $groups = $node instanceof AttributeGroupNode ? [$node] : [];
        foreach ($node->children() as $child) {
            $groups = [...$groups, ...self::collectAttributeGroups($child)];
        }

        return $groups;
    }

    private static function parse(string $source): Node
    {
        $result = (new PhpParser())->parse($source);
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);

        return $result->ast;
    }
}
