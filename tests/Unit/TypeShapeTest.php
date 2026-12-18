<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\Inheritance\TypeShape;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Declared types as Zend compiles and prints them (ADR-018) ────────
//
// zend_type_to_string_resolved() prints the class names first, then
// static, callable, object, array, string, int, float, bool (or false,
// or true), void and never, and null as `?T` when one other type is left;
// `iterable` compiles to Traversable|array.

final class TypeShapeTest extends TestCase
{
    /** @return array<string, array{string, string}> as declared; as Zend prints it */
    public static function types(): array
    {
        return [
            'int'                     => ['int', 'int'],
            'nullable'                => ['?int', '?int'],
            'null last'               => ['null|int', '?int'],
            'union order'             => ['int|string|null', 'string|int|null'],
            'every builtin'           => ['never|void|true|float|int|string|array|object|callable', 'callable|object|array|string|int|float|true|void|never'],
            'bool'                    => ['false|true', 'bool'],
            'false'                   => ['false|int', 'int|false'],
            'mixed'                   => ['mixed', 'mixed'],
            'null alone'              => ['null', 'null'],
            'classes first'           => ['int|A|B', 'A|B|int'],
            'nullable class'          => ['?A', '?A'],
            'iterable'                => ['iterable', 'Traversable|array'],
            'nullable iterable'       => ['?iterable', 'Traversable|array|null'],
            'iterable in a union'     => ['iterable|string', 'Traversable|array|string'],
            'static'                  => ['static', 'static'],
            'nullable static'         => ['?static', '?static'],
            'intersection'            => ['A&B', 'A&B'],
            'dnf'                     => ['(A&B)|null', '(A&B)|null'],
            'dnf with a class'        => ['C|(A&B)', 'C|(A&B)'],
            'case of builtins'        => ['INT|String', 'string|int'],
            'fully qualified builtin' => ['\\int', 'int'],
        ];
    }

    #[DataProvider('types')]
    #[Test]
    public function aTypePrintsAsZendPrintsIt(string $declared, string $printed): void
    {
        $type = self::type($declared);

        self::assertNotNull($type);
        self::assertSame($printed, $type->toString());
        self::assertSame($printed, TypeShape::parse($printed)->toString());
        self::assertEquals($type, TypeShape::parse($printed));
    }

    #[Test]
    public function classNamesAreResolvedByTheCaller(): void
    {
        $type = self::type(declared: '\\X\\Y|self|Foo|(A&B)', resolve: static fn(string $name): string => 'resolved:' . $name);

        self::assertNotNull($type);
        self::assertSame(['resolved:\\X\\Y', 'resolved:self', 'resolved:Foo', ['resolved:A', 'resolved:B']], $type->names);
        self::assertSame(0, $type->mask);
        self::assertFalse($type->intersection);
    }

    #[Test]
    public function withoutATypeThereIsNone(): void
    {
        self::assertNull(TypeShape::fromNode(node: null, resolve: static fn(string $name): string => $name));
    }

    #[Test]
    public function allowsTellsTheBuiltinTypes(): void
    {
        $type = TypeShape::parse('?int');

        self::assertTrue($type->allows(TypeShape::NULL));
        self::assertTrue($type->allows(TypeShape::LONG | TypeShape::STRING));
        self::assertFalse($type->allows(TypeShape::STRING));
        self::assertSame(TypeShape::ANY, TypeShape::parse('mixed')->mask);
        self::assertTrue(TypeShape::parse('A&B')->intersection);
    }

    /** @param (\Closure(string): string)|null $resolve */
    private static function type(string $declared, ?\Closure $resolve = null): ?TypeShape
    {
        // A return type: every type may stand there, static included.
        $ast = (new PhpParser())->parse("<?php function f(): {$declared} {}", new ParseConfig(bind: false, typeCheck: false))->ast;
        $fn  = $ast?->children()[0] ?? null;

        self::assertInstanceOf(FunctionNode::class, $fn);

        return TypeShape::fromNode(node: $fn->returnType(), resolve: $resolve ?? static fn(string $name): string => $name);
    }
}
