<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

/**
 * Successful normal transfer and its returned value.
 *
 * Preconditions: state and cell describe the same normal completion.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: the successor and boolean result of a certified predicate.
 * References: abstract expression evaluation.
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
}
