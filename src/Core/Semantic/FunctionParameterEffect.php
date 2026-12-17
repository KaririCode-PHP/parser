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
 * Example: an integer parameter replaced with false through a reference.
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
