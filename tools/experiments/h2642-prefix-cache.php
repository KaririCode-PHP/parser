<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;

/**
 * Disposable group-free line-local prefix cache. Every counted byte is
 * interpreted exactly as in the reference bridge, including malformed UTF-8.
 * No global state, no sharing between conversions, no sorting.
 */
final readonly class ExperimentalPrefixCache
{
    public function __construct(
        private string $source,
        private PositionEncoding $encoding,
        private int $block,
    ) {}

    /** @return list<int>|null */
    public function resolve(DiagnosticBag $bag): ?array
    {
        $size = strlen($this->source);
        $starts = [0];
        $offset = -1;
        while (($offset = strpos($this->source, "\n", $offset + 1)) !== false) {
            if (count($starts) === 8192) {
                // Preserve the original bounded algorithm when the line
                // table itself would exceed the experimental workspace cap.
                return (new BoundedLspCharacters($this->source, $this->encoding))->resolve($bag);
            }
            $starts[] = $offset + 1;
        }
        $cache = [];
        $characters = [];
        foreach ($bag->all() as $diagnostic) {
            foreach ([$diagnostic->span->start, $diagnostic->span->end] as $p) {
                if ($p->line < 1 || $p->offset < 0 || $p->offset > $size) {
                    return null;
                }
                $line = $p->line - 1;
                $start = $starts[$line] ?? null;
                if ($start === null || $p->offset < $start || $p->offset > ($starts[$line + 1] ?? $size)) {
                    return null;
                }
                $length = $p->offset - $start;
                if ($length < $this->block) {
                    $characters[] = $this->countBytes($start, $length);
                    continue;
                }
                $blockIndex = intdiv($length, $this->block);
                if (!isset($cache[$line])) {
                    $cache[$line] = [0];
                }
                $blocks = &$cache[$line];
                $next = count($blocks);
                while ($next <= $blockIndex) {
                    $blocks[] = $blocks[$next - 1] + $this->countBytes($start + ($next - 1) * $this->block, $this->block);
                    ++$next;
                }
                $boundary = $blockIndex * $this->block;
                $characters[] = $blocks[$blockIndex] + $this->countBytes($start + $boundary, $length - $boundary);
                unset($blocks);
            }
        }

        return $characters;
    }

    private function countBytes(int $offset, int $length): int
    {
        if ($length === 0) {
            return 0;
        }
        $text = substr($this->source, $offset, $length);
        $count = $length - (int) preg_match_all('/[\x80-\xBF]/', $text);
        if ($this->encoding === PositionEncoding::Utf16) {
            $count += (int) preg_match_all('/[\xF0-\xF4]/', $text);
        }

        return $count;
    }
}
