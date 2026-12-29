<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Restricted, noncoercive value constraints for function summaries.
 *
 * Preconditions: declarations are compiler-valid.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\FunctionSignatureTypes;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $ast = (new PhpParser())->parse('<?php function find(?int $id): void {}')->ast;
 * $function = $ast?->children()[0];
 * assert($function instanceof FunctionNode);
 *
 * $accepted = FunctionSignatureTypes::resolve($function->params()[0]->type());
 *
 * assert($accepted?->contains(AbstractTypeKind::Null_) === true);
 * assert(!$accepted->contains(AbstractTypeKind::String_));
 * $void = $function->returnType();   // a void function may not return a value
 * assert(!FunctionSignatureTypes::acceptsReturn($void, $accepted, explicitValue: true));
 * ```
 *
 * References: PHP type declarations and runtime value categories.
 *
 * @experimental
 */
final class FunctionSignatureTypes
{
    private const int MAX_PARTS = 16;

    public static function resolve(?Node $node): ?AbstractType
    {
        if ($node === null) {
            return AbstractType::unknown();
        }

        if (!$node instanceof TypeNode || $node->isIntersection()) {
            return null;
        }

        if ($node->isUnion()) {
            return self::union($node);
        }

        $type = self::builtin($node->name());

        return $type !== null && $node->isNullable() ? $type->join(AbstractType::of(Kind::Null_)) : $type;
    }

    private static function union(TypeNode $node): ?AbstractType
    {
        $parts = $node->parts();

        if ($parts === [] || count($parts) > self::MAX_PARTS) {
            return null;
        }

        $type = AbstractType::bottom();

        foreach ($parts as $part) {
            if (!$part instanceof TypeNode || $part->isUnion() || $part->isIntersection()) {
                return null;
            }

            $resolved = self::resolve($part);

            if ($resolved === null) {
                return null;
            }

            $type = $type->join($resolved);
        }

        return $type;
    }

    public static function scalarValues(): AbstractType
    {
        return AbstractType::of(...[Kind::Null_, Kind::True_, Kind::False_, Kind::Integer, Kind::Float_, Kind::String_]);
    }

    private static function builtin(string $name): ?AbstractType
    {
        return match (strtolower($name)) {
            'mixed' => AbstractType::unknown(),
            'int' => AbstractType::of(Kind::Integer),
            'float' => AbstractType::of(Kind::Float_),
            'string' => AbstractType::of(Kind::String_),
            'bool' => AbstractType::of(Kind::True_, Kind::False_),
            'true' => AbstractType::of(Kind::True_),
            'false' => AbstractType::of(Kind::False_),
            'null' => AbstractType::of(Kind::Null_),
            'array' => AbstractType::of(Kind::Array_),
            'object' => AbstractType::of(Kind::Object_),
            default => null,
        };
    }

    public static function acceptsReturn(?Node $declared, AbstractType $value, bool $explicitValue): bool
    {
        if ($declared instanceof TypeNode && strtolower($declared->name()) === 'void') {
            return !$explicitValue;
        }

        // Falling off a non-void declared return type is a TypeError,
        // even when null belongs to that type.
        if (!$explicitValue && $declared !== null) {
            return false;
        }

        $type = self::resolve($declared);

        return $type !== null && $value->isSubtypeOf($type);
    }
}
