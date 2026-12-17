<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Successful normal transfer and its returned value.
 *
 * Preconditions: state and cell describe the same normal completion.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: the successor and boolean result of a certified predicate.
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
