<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * One certified positional parameter and its normal-return effect.
 *
 * Preconditions: replacement denotes an unconditional, nonretained reference
 * write; null means pass by value. Expose permits reachable heap escape.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 * // function reset(int &$attempts): the caller's variable ends up false
 * $false = AbstractType::of(AbstractTypeKind::False_);
 * $effect = new FunctionParameterEffect($integer, replacement: $false);
 *
 * assert($effect->replacement !== null && !$effect->exposes);
 * assert(FunctionParameterEffect::scalar($integer));
 * assert(!FunctionParameterEffect::scalar(AbstractType::of(AbstractTypeKind::Array_)));
 * ```
 *
 * References: PHP parameter passing and abstract effect summaries.
 *
 * @experimental
 */
final readonly class FunctionParameterEffect
{
    public function __construct(
        public AbstractType $accepted,
        public ?AbstractType $replacement = null,
        public bool $exposes = false,
    ) {
        if ($accepted->isBottom() || ($replacement !== null && !self::scalar($replacement))) {
            throw new \InvalidArgumentException('Unsupported parameter effect');
        }

        if ($replacement !== null && $exposes) {
            throw new \InvalidArgumentException('Reference escape is not modelled');
        }
    }

    public static function scalar(AbstractType $type): bool
    {
        return !$type->isBottom() && $type->isSubtypeOf(AbstractType::of(...[
            Kind::Null_,
            Kind::True_,
            Kind::False_,
            Kind::Integer,
            Kind::Float_,
            Kind::String_,
        ]));
    }
}
