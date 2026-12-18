<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Captured pre-call argument value and optional writable local identity.
 *
 * Preconditions: local is present only for a simple local variable.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: the value of a local passed to a certified function.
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
