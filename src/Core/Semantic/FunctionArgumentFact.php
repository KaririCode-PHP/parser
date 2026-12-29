<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Captured pre-call argument value and optional writable local identity.
 *
 * Preconditions: local is present only for a simple local variable.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionArgumentFact;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $total = new HeapCell(AbstractType::of(AbstractTypeKind::Integer), PointsToSet::nonHeap());
 * $fact  = new FunctionArgumentFact(cell: $total, local: '$total', keys: null);
 *
 * assert($fact->local === '$total');   // a by-reference effect may write back to it
 * assert($fact->cell->type->contains(AbstractTypeKind::Integer));
 * ```
 *
 * References: PHP argument evaluation and reference binding.
 *
 * @experimental
 */
final readonly class FunctionArgumentFact
{
    /** @param non-empty-list<int|string>|null $keys */
    public function __construct(
        public HeapCell $cell,
        public ?string $local,
        public ?array $keys,
    ) {}
}
