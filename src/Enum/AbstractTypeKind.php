<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Disjoint runtime value categories; booleans retain their literal truth value.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $nullableInt = AbstractType::of(AbstractTypeKind::Null_, AbstractTypeKind::Integer);
 *
 * assert($nullableInt->contains(AbstractTypeKind::Null_));
 * assert((AbstractTypeKind::Null_->bit() & AbstractTypeKind::Integer->bit()) === 0);
 * ```
 *
 * References: PHP type system and powerset abstract domains.
 *
 * @experimental
 */
enum AbstractTypeKind
{
    case Null_;
    case False_;
    case True_;
    case Integer;
    case Float_;
    case String_;
    case Array_;
    case Resource_;
    case Object_;

    public function bit(): int
    {
        return match ($this) {
            self::Null_ => 1,
            self::False_ => 2,
            self::True_ => 4,
            self::Integer => 8,
            self::Float_ => 16,
            self::String_ => 32,
            self::Array_ => 64,
            self::Resource_ => 128,
            self::Object_ => 256,
        };
    }
}
