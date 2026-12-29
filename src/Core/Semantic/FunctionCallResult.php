<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Successful normal transfer and its returned value.
 *
 * Preconditions: state and cell describe the same normal completion.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\FunctionCallResult;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $returns = static function (AbstractTypeKind $kind, bool $mayThrow): FunctionCallResult {
 *     $cell = new HeapCell(AbstractType::of($kind), PointsToSet::nonHeap());
 *
 *     return new FunctionCallResult(HeapFlowState::empty(), $cell, keys: null, mayThrow: $mayThrow);
 * };
 *
 * $joined = $returns(AbstractTypeKind::True_, false)->join($returns(AbstractTypeKind::False_, true));
 *
 * assert($joined !== null && $joined->mayThrow);
 * assert($joined->cell->type->contains(AbstractTypeKind::False_));
 * ```
 *
 * References: abstract expression evaluation.
 *
 * @experimental
 */
final readonly class FunctionCallResult
{
    /** @param non-empty-list<int|string>|null $keys */
    public function __construct(
        public HeapFlowState $state,
        public HeapCell $cell,
        public ?array $keys,
        public bool $mayThrow,
    ) {}

    public function join(self $other): ?self
    {
        $state = $this->state->join($other->state);

        return $state->isInvalidated() ? null : new self(
            state: $state,
            cell: $this->cell->join($other->cell),
            keys: $this->keys === $other->keys ? $this->keys : null,
            mayThrow: $this->mayThrow || $other->mayThrow,
        );
    }
}
