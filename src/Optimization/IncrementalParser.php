<?php

declare(strict_types=1);

namespace KaririCode\Parser\Optimization;

use KaririCode\Parser\ValueObject\ChangeRegion;

// ── Incremental Parser — O(k) Re-Parse ───────────────────────────────
//
// SPEC-003 §P3 (Adaptive Context). Identifies the minimal region
// affected by an edit and re-parses only that region. Full subtree
// grafting deferred to V4.1 (Conformance Level 3).
//
// GAP-3: hoisted strlen() (ADR-008 §3)
// GAP-4: isset() boundary set (ADR-008 §4)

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
