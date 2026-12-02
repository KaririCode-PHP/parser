<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;

/**
 * Per-conversion workspace for bounded Unicode endpoint counting.
 * Refusal preserves the public bridge's legacy interpretation of invalid spans.
 *
 * Preconditions: the bridge admits bounded diagnostic bags and source sizes.
 *
 * Thread-safety: immutable per-conversion workspace.
 *
 * Side effects: none outside the local endpoint table.
 *
 * Example: (new BoundedLspCharacters($source, $encoding))->resolve($bag).
 *
 * References: LspDiagnosticBridge, PERF-H.2.6 and Spec V4.3.3.
 *
 * @internal
 */
final readonly class BoundedLspCharacters
{
    public function __construct(
        private string $source,
        private PositionEncoding $encoding,
    ) {}

    /** @return list<int>|null */
    public function resolve(DiagnosticBag $bag): ?array
    {
        $groups = $this->groupEndpoints($bag);
        if ($groups === null) {
            return null;
        }

        ksort($groups, SORT_NUMERIC);

        return $this->resolveGroups($groups, $bag->count() * 2);
    }

    /** @return array<int, non-empty-array<int, int>>|null */
    private function groupEndpoints(DiagnosticBag $bag): ?array
    {
        $groups  = [];
        $ordinal = 0;
        $size    = \strlen($this->source);
        foreach ($bag->all() as $diagnostic) {
            foreach ([$diagnostic->span->start, $diagnostic->span->end] as $position) {
                if ($position->line < 1 || $position->offset < 0 || $position->offset > $size) {
                    return null;
                }
                $groups[$position->line - 1][$ordinal++] = $position->offset;
            }
        }

        return $groups;
    }

    /**
     * @param array<int, non-empty-array<int, int>> $groups
     *
     * @return list<int>|null
     */
    private function resolveGroups(array $groups, int $count): ?array
    {
        $characters = array_fill(start_index: 0, count: $count, value: 0);
        $line       = 0;
        $start      = 0;
        foreach ($groups as $wanted => $offsets) {
            $next = $this->advanceLine($start, $wanted - $line);
            if ($next === null || !$this->withinLine($next, $offsets)) {
                return null;
            }
            $start = $next;
            $line  = $wanted;
            $this->countLine(start: $start, offsets: $offsets, characters: $characters);
        }

        return array_values($characters);
    }

    private function advanceLine(int $start, int $remaining): ?int
    {
        while ($remaining > 0) {
            $newline = strpos(haystack: $this->source, needle: "\n", offset: $start);
            if ($newline === false) {
                return null;
            }
            $start = $newline + 1;
            --$remaining;
        }

        return $start;
    }

    /** @param non-empty-array<int, int> $offsets */
    private function withinLine(int $start, array $offsets): bool
    {
        $newline = strpos(haystack: $this->source, needle: "\n", offset: $start);
        $end     = $newline === false ? \strlen($this->source) : $newline + 1;

        return min($offsets) >= $start && max($offsets) <= $end;
    }

    /**
     * @param non-empty-array<int, int> $offsets
     * @param array<int, int> $characters
     */
    private function countLine(int $start, array $offsets, array &$characters): void
    {
        asort($offsets, SORT_NUMERIC);
        $position = $start;
        $count    = 0;
        foreach ($offsets as $ordinal => $end) {
            while ($position < $end) {
                $length = min(8192, $end - $position);
                $count += $this->countSegment(substr(string: $this->source, offset: $position, length: $length));
                $position += $length;
            }
            $characters[$ordinal] = $count;
        }
    }

    private function countSegment(string $segment): int
    {
        $count = \strlen($segment) - (int) preg_match_all('/[\x80-\xBF]/', $segment);
        if ($this->encoding === PositionEncoding::Utf16) {
            $count += (int) preg_match_all('/[\xF0-\xF4]/', $segment);
        }

        return $count;
    }
}
