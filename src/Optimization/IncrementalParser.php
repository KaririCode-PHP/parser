<?php

declare(strict_types=1);

namespace KaririCode\Parser\Optimization;

use KaririCode\Parser\ValueObject\ChangeRegion;

/**
 * Widens an edited region to the nearest statement boundaries — `;`, `{`,
 * `}` or a newline — so an editor re-parses only what the edit could have
 * changed.
 *
 * Preconditions: the region's offsets lie inside the source.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $region = (new IncrementalParser())->expandToBoundary($source, new ChangeRegion(120, 124));
 *
 * References: ADR-008; SPEC-003 §P3. ARFA 1.3 P3: work proportional to the
 * edit.
 */
final class IncrementalParser
{
    // GAP-4: isset() map replaces in_array() O(4) linear scan
    /** @var array<string, true> */
    private static array $boundarySet = [';' => true, '{' => true, '}' => true, "\n" => true];

    public function expandToBoundary(string $source, ChangeRegion $region): ChangeRegion
    {
        // GAP-3: hoisted strlen()
        $len   = \strlen($source);
        $start = max(0, $region->startOffset - 1);
        $end   = min($len - 1, $region->endOffset + 1);

        // Expand backwards to boundary
        while ($start > 0 && !isset(self::$boundarySet[$source[$start]])) {
            --$start;
        }

        // Expand forwards to boundary
        while ($end < $len - 1 && !isset(self::$boundarySet[$source[$end]])) {
            ++$end;
        }

        return new ChangeRegion($start, $end);
    }
}
