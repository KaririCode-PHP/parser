<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Contract\SymbolResolver;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\Core\Visitor\NameResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NameResolutionContractTest extends TestCase
{
    #[Test]
    public function namespaceAndClassImportsRemainIndependentOfFunctionAndConstantImports(): void
    {
        $resolver = new NameResolver();
        $resolver->beginTraversal();
        $span = Span::zero();
        $namespace = new NamespaceNode('App', [], $span);
        $resolver->enterNode($namespace);
        $resolver->enterNode(new UseNode(name: '\\Vendor\\Package', alias: 'Alias', type: 'class', nodeSpan: $span));
        $resolver->enterNode(new UseNode(name: 'Vendor\\Utility\\Alias', alias: 'Alias', type: 'function', nodeSpan: $span));
        $resolver->enterNode(new UseNode(name: 'Vendor\\Constants\\Alias', alias: 'Alias', type: 'const', nodeSpan: $span));
        $resolver->enterNode(new UseNode(name: 'Vendor\\Other', alias: null, type: 'class', nodeSpan: $span));

        self::assertSame('App', $resolver->namespace_());
        self::assertSame(['alias' => 'Vendor\\Package', 'other' => 'Vendor\\Other'], $resolver->useMap());
        self::assertSame('Vendor\\Package\\Child', $resolver->resolve('ALIAS\\Child'));
        self::assertSame('Vendor\\Other', $resolver->resolve('Other'));
        self::assertSame('App\\Alias', $resolver->resolve('namespace\\Alias'));
        self::assertSame('App\\Local', $resolver->resolve('Local'));
        self::assertSame('Root\\Local', $resolver->resolve('\\Root\\Local'));

        foreach (['self', 'parent', 'static', 'TRUE', 'False', 'null'] as $special) {
            self::assertSame($special, $resolver->resolve($special));
        }

        $resolver->leaveNode($namespace);
        self::assertSame('App', $resolver->namespace_(), 'semicolon namespace applies to later siblings');
        $resolver->endTraversal();
        self::assertSame('', $resolver->namespace_());
        self::assertSame([], $resolver->useMap());
        self::assertSame('Local', $resolver->resolve('namespace\\Local'));
    }

    #[Test]
    public function emptyBracedNamespaceRestoresEnclosingContext(): void
    {
        $resolver = new NameResolver();
        $span = Span::zero();
        $outer = new NamespaceNode('Outer', [], $span);
        $inner = (new NamespaceNode('Inner', [], $span))->withAttribute('bracedNamespace', true);
        $resolver->enterNode($outer);
        $resolver->enterNode(new UseNode(name: 'Vendor\\Item', alias: 'Item', type: 'class', nodeSpan: $span));
        $resolver->enterNode($inner);
        self::assertSame('Inner\\Item', $resolver->resolve('Item'));
        $resolver->leaveNode($inner);

        self::assertSame('Outer', $resolver->namespace_());
        self::assertSame('Vendor\\Item', $resolver->resolve('Item'));
    }

    #[Test]
    public function externalResolverIsFallbackAndReceivesOriginalName(): void
    {
        $external = new class implements SymbolResolver {
            /** @var list<string> */
            public array $queries = [];

            #[\Override]
            public function resolve(string $name): ?SymbolKind
            {
                $this->queries[] = $name;

                return $name === 'Vendor\\Service' ? SymbolKind::Class_ : null;
            }
        };

        $binder = new NameBinder($external);
        self::assertTrue($binder->isKnownSymbol('strlen'));
        self::assertSame([], $external->queries);
        self::assertTrue($binder->isKnownSymbol('Vendor\\Service'));
        self::assertFalse($binder->isKnownSymbol('Missing\\Service'));
        self::assertSame(['Vendor\\Service', 'Missing\\Service'], $external->queries);
        self::assertFalse((new NameBinder())->isKnownSymbol('Missing\\Service'));
    }
}
