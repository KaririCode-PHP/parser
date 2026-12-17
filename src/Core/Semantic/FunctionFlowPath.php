<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * One pending path in an acyclic function CFG.
 *
 * Preconditions: visited vertices belong to the same CFG.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a separate state for each branch of an if.
 * References: bounded symbolic path exploration.
 *
 * @experimental
 */
final readonly class FunctionFlowPath
{
    /** @param array<int, true> $visited */
    public function __construct(
        public int $vertex,
        public FunctionInferenceFrame $frame,
        private array $visited = [],
    ) {}

    public function advance(int $vertex, FunctionInferenceFrame $frame): ?self
    {
        if ($vertex === $this->vertex || isset($this->visited[$vertex])) {
            return null;
        }

        return new self(vertex: $vertex, frame: $frame, visited: $this->visited + [$this->vertex => true]);
    }
}
