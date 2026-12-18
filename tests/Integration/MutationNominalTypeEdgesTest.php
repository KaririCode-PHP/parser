<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use KaririCode\Parser\Core\Semantic\NominalTypeResolver;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * NominalTypeResolver on each built-in type and on the shapes it refuses
 * to judge. Without coercion: a type accepts a kind exactly when PHP's
 * strict mode passes every value of that kind unchanged.
 */
final class MutationNominalTypeEdgesTest extends TestCase
{
    /** @return array<string, array{TypeNode, AbstractType, bool}> */
    public static function builtins(): array
    {
        return [
            'float takes floats'           => [self::type('float'), AbstractType::of(Kind::Float_), true],
            'string takes strings'         => [self::type('string'), AbstractType::of(Kind::String_), true],
            'true takes true'              => [self::type('true'), AbstractType::of(Kind::True_), true],
            'true refuses false'           => [self::type('true'), AbstractType::of(Kind::False_), false],
            'false takes false'            => [self::type('false'), AbstractType::of(Kind::False_), true],
            'array takes arrays'           => [self::type('array'), AbstractType::of(Kind::Array_), true],
            'object takes any object'      => [self::type('object'), AbstractType::of(Kind::Object_), true],
            'bool refuses integers'        => [self::type('bool'), AbstractType::of(Kind::Integer), false],
            'a nullable type takes null'   => [self::nullable('int'), AbstractType::of(Kind::Integer, Kind::Null_), true],
            'a nullable type takes no more' => [self::nullable('int'), AbstractType::of(Kind::String_), false],
            'int refuses null'             => [self::type('int'), AbstractType::of(Kind::Null_), false],
        ];
    }

    #[DataProvider('builtins')]
    #[Test]
    public function eachBuiltInTypeTakesItsKinds(TypeNode $type, AbstractType $value, bool $accepted): void
    {
        self::assertSame($accepted, self::resolver()->accepts($type, $value));
    }

    #[Test]
    public function anEmptyPartLeavesTheWholeTypeUnjudged(): void
    {
        // The shape is checked whole: an arm that accepts does not cover a malformed one.
        $value = AbstractType::of(Kind::Integer);

        foreach ([true, false] as $union) {
            $empty = new TypeNode('', false, $union, !$union, [], Span::zero());
            self::assertFalse(self::resolver()->accepts(new TypeNode('', false, true, false, [self::type('int'), $empty], Span::zero()), $value));
        }
    }

    private static function type(string $name): TypeNode
    {
        return new TypeNode($name, false, false, false, [], Span::zero());
    }

    private static function nullable(string $name): TypeNode
    {
        return new TypeNode($name, true, false, false, [], Span::zero());
    }

    private static function resolver(): NominalTypeResolver
    {
        $result = (new PhpParser())->parse('<?php class Base {}', new ParseConfig(bind: false, typeCheck: false));
        self::assertInstanceOf(BlockNode::class, $result->ast);
        $index = NominalTypeIndex::fromBlock($result->ast);
        self::assertNotNull($index);
        $owner = $index->declaration('Base');
        self::assertNotNull($owner);

        return new NominalTypeResolver($index, $owner);
    }
}
