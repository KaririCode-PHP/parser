<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Category constraints for native predicates and singleton literals.
 *
 * Preconditions: native predicate identity is certified by the caller.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\PredicateConstraints;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $integer = PredicateConstraints::native('\is_int');
 * assert($integer !== null);
 *
 * $rest = PredicateConstraints::complement($integer);
 *
 * assert($rest->contains(AbstractTypeKind::String_) && !$rest->contains(AbstractTypeKind::Integer));
 * assert(PredicateConstraints::native('is_int') === null);   // only the fully qualified function
 * ```
 *
 * References: PHP type predicates and abstract powerset lattices.
 *
 * @experimental
 */
final class PredicateConstraints
{
    public static function native(string $name): ?AbstractType
    {
        return match (strtolower($name)) {
            '\is_int', '\is_integer', '\is_long' => AbstractType::of(Kind::Integer),
            '\is_string' => AbstractType::of(Kind::String_),
            '\is_float', '\is_double' => AbstractType::of(Kind::Float_),
            '\is_bool' => AbstractType::of(Kind::True_, Kind::False_),
            '\is_null' => AbstractType::of(Kind::Null_),
            '\is_array' => AbstractType::of(Kind::Array_),
            '\is_object' => AbstractType::of(Kind::Object_),
            '\is_scalar' => AbstractType::of(...[Kind::Integer, Kind::Float_, Kind::String_, Kind::True_, Kind::False_]),
            default => null,
        };
    }

    /** Complement of a constraint consisting of complete value categories. */
    public static function complement(AbstractType $type): AbstractType
    {
        return AbstractType::of(...array_filter(Kind::cases(), static fn(Kind $kind): bool => !$type->contains($kind)));
    }
}
