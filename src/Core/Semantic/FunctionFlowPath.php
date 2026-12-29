<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * One pending path in an acyclic function CFG.
 *
 * Preconditions: visited vertices belong to the same CFG.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\FunctionFlowPath;
 * use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
 *
 * $frame = FunctionInferenceFrame::fromParameters([]);
 * assert($frame !== null);
 *
 * $path = new FunctionFlowPath(vertex: 0, frame: $frame);
 * $next = $path->advance(1, $frame);
 *
 * assert($next !== null && $next->vertex === 1);
 * assert($next->advance(0, $frame) === null);   // a cycle ends the inference
 * ```
 *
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
