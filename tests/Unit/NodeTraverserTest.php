<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\NameResolver;
use KaririCode\Parser\Core\Visitor\NodeTraverser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NodeTraverserTest extends TestCase
{
    #[Test]
    public function aReplacementDeepInTheTreeReachesTheResultAndTheInputStaysAsItWas(): void
    {
        $ast = self::parse('<?php $total = 1 + 1; echo 1;');

        $doubled = (new NodeTraverser())->addVisitor(new class implements NodeVisitor {
            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                return null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                return $node instanceof LiteralNode && $node->value() === '1'
                    ? new LiteralNode($node->literalKind(), '2', $node->span())
                    : null;
            }
        })->traverse($ast);

        $printer = new PrettyPrinter();
        self::assertStringContainsString('$total = (2 + 2);', $printer->printFile($doubled));
        self::assertStringContainsString('echo 2;', $printer->printFile($doubled));
        self::assertStringContainsString('$total = (1 + 1);', $printer->printFile($ast));
        self::assertNotSame($ast, $doubled);
    }

    #[Test]
    public function visitorsSeeEveryNodeOnTheWayInAndOutAndAnUntouchedTreeIsReturnedAsIs(): void
    {
        $ast      = self::parse('<?php 1;');
        $recorder = new class implements NodeVisitor {
            /** @var list<string> */
            public array $calls = [];

            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                $this->calls[] = 'enter ' . $node->kind()->name;

                return null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                $this->calls[] = 'leave ' . $node->kind()->name;

                return null;
            }
        };

        $result = (new NodeTraverser())->addVisitor($recorder)->traverse($ast);

        self::assertSame($ast, $result);
        self::assertSame(
            ['enter Block', 'enter Expression', 'enter Literal', 'leave Literal', 'leave Expression', 'leave Block'],
            $recorder->calls,
        );
        self::assertSame([$ast], (new NodeTraverser())->traverseArray([$ast]));
    }

    #[Test]
    public function nameResolverAnnotationsReachTheTraversedTree(): void
    {
        $ast = self::parse('<?php namespace App; use Lib\Thing; use function Lib\helper; new Thing(); new helper(); Foo::bar(); \Root\X::y();');

        $resolved = (new NodeTraverser())->addVisitor(new NameResolver())->traverse($ast);

        self::assertSame(['Lib\Thing', 'App\helper', 'App\Foo', 'Root\X'], self::resolvedNames($resolved));
        self::assertSame([], array_filter(self::names($ast), static fn(NameNode $name): bool => $name->attribute('resolvedName') !== null), 'the input tree has no annotations');
    }

    #[Test]
    public function namespaceAliasesAreCaseInsensitiveAndDoNotLeak(): void
    {
        $resolver = new NameResolver();
        $traverser = (new NodeTraverser())->addVisitor($resolver);
        $first = $traverser->traverse(self::parse('<?php namespace App; use Lib\Thing as Alias; new ALIAS(); new namespace\Thing();'));
        $second = $traverser->traverse(self::parse('<?php new Alias();'));

        self::assertSame(['Lib\Thing', 'App\Thing'], self::resolvedNames($first));
        self::assertSame(['Alias'], self::resolvedNames($second));
    }

    #[Test]
    public function bracedAndSiblingNamespacesHaveIndependentImports(): void
    {
        $ast = self::parse('<?php namespace A { use Lib\One as Alias; new Alias(); } namespace B {} namespace { new Alias(); }');
        $traverser = (new NodeTraverser())->addVisitor(new NameResolver());
        self::assertSame(['Lib\One', 'Alias'], self::resolvedNames($traverser->traverse($ast)));
        self::assertStringContainsString('namespace B {', (new PrettyPrinter())->printFile($ast));

        $flat = self::parse('<?php namespace A; use Lib\One as Alias; new Alias(); namespace B; new Alias();');
        $roots = $traverser->traverseArray($flat->children());
        self::assertSame(['Lib\One', 'B\Alias'], array_merge(...array_map(self::resolvedNames(...), $roots)));
    }

    #[Test]
    public function dynamicVariableExpressionSurvivesPrintingAndTraversal(): void
    {
        $ast = self::parse('<?php echo ${$prefix . $suffix};');
        $printed = (new PrettyPrinter())->printFile($ast);
        self::assertStringContainsString('${($prefix . $suffix)}', $printed);
        self::assertFalse((new PhpParser())->parse($printed)->hasErrors());

        $changed = (new NodeTraverser())->addVisitor(new class implements NodeVisitor {
            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                return $node instanceof \KaririCode\Parser\Core\AST\Expr\VariableNode && $node->name() === '$prefix'
                    ? new \KaririCode\Parser\Core\AST\Expr\VariableNode('$other', $node->span())
                    : null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                return null;
            }
        })->traverse($ast);

        self::assertStringContainsString('${($other . $suffix)}', (new PrettyPrinter())->printFile($changed));
        self::assertStringContainsString('$prefix', (new PrettyPrinter())->printFile($ast));
    }

    #[Test]
    public function modifiedInterpolationIsPrintedFromItsChildren(): void
    {
        $ast = self::parse('<?php echo "hello {$user->name}";');
        $visitor = new class implements NodeVisitor {
            #[\Override]
            public function enterNode(Node $node): ?Node
            {
                return $node instanceof \KaririCode\Parser\Core\AST\Expr\VariableNode && $node->name() === '$user'
                    ? new \KaririCode\Parser\Core\AST\Expr\VariableNode('$customer', $node->span())
                    : null;
            }

            #[\Override]
            public function leaveNode(Node $node): ?Node
            {
                return null;
            }
        };
        $changed = (new NodeTraverser())->addVisitor($visitor)->traverse($ast);
        $printer = new PrettyPrinter(strict: true);

        self::assertStringContainsString('hello {$customer->name}', $printer->printFile($changed));
        self::assertStringContainsString('hello {$user->name}', $printer->printFile($ast));
        self::assertFalse((new PhpParser())->parse($printer->printFile($changed))->hasErrors());
    }

    #[Test]
    public function strictPrinterRejectsErrorNodes(): void
    {
        $this->expectException(\KaririCode\Parser\Exception\ConfigurationException::class);
        $this->expectExceptionCode(9991);
        $ast = self::parse('<?php echo ;');
        (new PrettyPrinter(strict: true))->printFile($ast);
    }

    private static function parse(string $source): Node
    {
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertInstanceOf(Node::class, $ast);

        return $ast;
    }

    /** @return list<mixed> */
    private static function resolvedNames(Node $tree): array
    {
        return array_map(static fn(NameNode $name): mixed => $name->attribute('resolvedName') ?? $name->name(), self::names($tree));
    }

    /** @return list<NameNode> */
    private static function names(Node $node): array
    {
        $names = $node->kind() === NodeKind::Name && $node instanceof NameNode ? [$node] : [];

        foreach ($node->children() as $child) {
            $names = [...$names, ...self::names($child)];
        }

        return $names;
    }
}
