<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Optimization;

use KaririCode\Parser\ValueObject\ChangeRegion;

/**
 * Estimates a textual edit region using delimiters. This is a heuristic,
 * not a lexical boundary finder or an incremental parsing implementation.
 *
 * Preconditions: the region's offsets lie inside the source.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Optimization\IncrementalParser;
 * use KaririCode\Parser\ValueObject\ChangeRegion;
 *
 * $source = '<?php $a = 1; $total = 25; $b = 2;';
 * $edit = new ChangeRegion(strpos($source, '25'), strpos($source, '25') + 2);
 *
 * $region = (new IncrementalParser())->expandToBoundary($source, $edit);
 * assert($region->startOffset < $edit->startOffset && $region->endOffset > $edit->endOffset);
 * ```
 *
 * References: ADR-008; SPEC-003 §P3. ARFA 1.3 P3: work proportional to the
 * edit.
 *
 * @experimental
 */
final class IncrementalParser
{
    /** Statement boundaries, as an isset() map (GAP-4). */
    private const array BOUNDARY = [';' => true, '{' => true, '}' => true, "\n" => true];

    public function expandToBoundary(string $source, ChangeRegion $region): ChangeRegion
    {
        // GAP-3: hoisted strlen()
        $len   = \strlen($source);
        if ($len === 0) {
            return new ChangeRegion(0, 0);
        }

        $start = min($len - 1, max(0, $region->startOffset - 1));
        $end   = max($start, min($len - 1, $region->endOffset + 1));

        // Expand backwards to boundary
        while ($start > 0 && !isset(self::BOUNDARY[$source[$start]])) {
            --$start;
        }

        // Expand forwards to boundary
        while ($end < $len - 1 && !isset(self::BOUNDARY[$source[$end]])) {
            ++$end;
        }

        return new ChangeRegion($start, $end);
    }
}
