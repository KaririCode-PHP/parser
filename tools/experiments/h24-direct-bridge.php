<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\Position;

// ── LSP Diagnostic Bridge ────────────────────────────────────────────
//
// Spans hold byte offsets; LSP characters are counted in the negotiated
// PositionEncodingKind (UTF-16 by default, LSP 3.17). Conversion needs
// the source text and is done without ext-mbstring: in UTF-8, code
// points = bytes − continuation bytes (0x80–0xBF); UTF-16 adds one unit
// per 4-byte sequence (lead byte 0xF0–0xF4).

/**
 * Converts diagnostics into Language Server Protocol diagnostics, counting
 * characters in the negotiated position encoding (UTF-16 by default)
 * without ext-mbstring.
 *
 * Preconditions: `$source` is the text the diagnostics' byte offsets point
 * into, as UTF-8.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $lsp = (new LspDiagnosticBridge())->toLsp($result->diagnostics, $source, PositionEncoding::Utf16);
 *
 * References: LSP 3.17 (Diagnostic, PositionEncodingKind). ARFA 1.3 P4: one
 * protocol adapter.
 */
final class DirectLspBridge
{
    /** @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, message: string, severity: int, code: int, source: string}> */
    public function toLsp(DiagnosticBag $bag, string $source, PositionEncoding $encoding = PositionEncoding::Utf16): array
    {
        if ($bag->count() === 0) {
            return [];
        }

        if ($encoding !== PositionEncoding::Utf8 && $bag->count() >= 16 && $bag->count() <= 1024 && strlen($source) <= 1048576) {
            $characters = self::boundedCharacters($bag, $source, $encoding);
            if ($characters !== null) {
                return self::renderBounded($bag, $characters);
            }
        }

        $lineStarts = [0];
        $offset     = -1;

        while (($offset = strpos(haystack: $source, needle: "\n", offset: $offset + 1)) !== false) {
            $lineStarts[] = $offset + 1;
        }

        return array_map(
            static fn(Diagnostic $d): array => [
                'range' => [
                    'start' => self::position(p: $d->span->start, source: $source, lineStarts: $lineStarts, encoding: $encoding),
                    'end'   => self::position(p: $d->span->end, source: $source, lineStarts: $lineStarts, encoding: $encoding),
                ],
                'message'  => $d->message,
                'severity' => match ($d->severity) {
                    Severity::Error   => 1,
                    Severity::Warning => 2,
                    Severity::Info    => 3,
                    Severity::Hint    => 4,
                },
                'code'   => $d->code,
                'source' => 'kariricode-parser',
            ],
            $bag->all(),
        );
    }

    /**
     * @param list<int> $lineStarts
     *
     * @return array{line: int, character: int}
     */
    private static function position(Position $p, string $source, array $lineStarts, PositionEncoding $encoding): array
    {
        $line      = max(0, $p->line - 1);
        $lineStart = $lineStarts[$line] ?? 0;
        // The UTF-8 prefix length is a clamped byte distance.
        if ($encoding === PositionEncoding::Utf8) {
            return ['line' => $line, 'character' => max(0, min(strlen($source), $p->offset) - $lineStart)];
        }

        $prefix    = substr(string: $source, offset: $lineStart, length: max(0, $p->offset - $lineStart));
        $bytes     = \strlen($prefix);

        $character = match ($encoding) {
            PositionEncoding::Utf8  => $bytes,
            PositionEncoding::Utf32 => $bytes - (int) preg_match_all('/[\x80-\xBF]/', $prefix),
            PositionEncoding::Utf16 => $bytes - (int) preg_match_all('/[\x80-\xBF]/', $prefix) + (int) preg_match_all('/[\xF0-\xF4]/', $prefix),
        };

        return ['line' => $line, 'character' => $character];
    }

    /**
     * Retain only queried endpoints, grouped by line. The coordinate array
     * is flat; all groups are destroyed before output records are constructed.
     * Refuse inconsistent coordinates rather than reinterpret legacy semantics.
     *
     * @return list<int>|null
     */
    private static function boundedCharacters(DiagnosticBag $bag, string $source, PositionEncoding $encoding): ?array
    {
        $groups = [];
        $ordinal = 0;
        $size = strlen($source);
        foreach ($bag->all() as $d) {
            foreach ([$d->span->start, $d->span->end] as $p) {
                if ($p->line < 1 || $p->offset < 0 || $p->offset > $size) {
                    return null;
                }
                $groups[$p->line - 1][$ordinal++] = $p->offset;
            }
        }
        ksort($groups, SORT_NUMERIC);
        $characters = array_fill(0, $ordinal, 0);
        $line = 0;
        $start = 0;
        foreach ($groups as $wanted => $offsets) {
            while ($line < $wanted) {
                $newline = strpos($source, "\n", $start);
                if ($newline === false) {
                    return null;
                }
                $start = $newline + 1;
                ++$line;
            }
            $newline = strpos($source, "\n", $start);
            $end = $newline === false ? $size : $newline + 1;
            if (min($offsets) < $start || max($offsets) > $end) {
                return null;
            }
            self::countLine($source, $start, $offsets, $encoding, $characters);
            unset($groups[$wanted]);
        }

        return $characters;
    }

    /** @param array<int, int> $offsets @param list<int> $characters */
    private static function countLine(string $source, int $start, array $offsets, PositionEncoding $encoding, array &$characters): void
    {
        if ($encoding === PositionEncoding::Utf8) {
            foreach ($offsets as $ordinal => $end) {
                $characters[$ordinal] = $end - $start;
            }

            return;
        }
        asort($offsets, SORT_NUMERIC);
        $position = $start;
        $count = 0;
        foreach ($offsets as $ordinal => $end) {
            while ($position < $end) {
                $length = min(8192, $end - $position);
                $segment = substr($source, $position, $length);
                $count += $length - (int) preg_match_all('/[\x80-\xBF]/', $segment);
                if ($encoding === PositionEncoding::Utf16) {
                    $count += (int) preg_match_all('/[\xF0-\xF4]/', $segment);
                }
                $position += $length;
            }
            $characters[$ordinal] = $count;
        }
    }

    private static function renderBounded(DiagnosticBag $bag, array $characters): array
    {
        $out = [];
        foreach ($bag->all() as $i => $d) {
            $out[] = [
                'range' => [
                    'start' => ['line' => $d->span->start->line - 1, 'character' => $characters[2 * $i]],
                    'end' => ['line' => $d->span->end->line - 1, 'character' => $characters[2 * $i + 1]],
                ],
                'message' => $d->message,
                'severity' => match ($d->severity) {
                    Severity::Error => 1,
                    Severity::Warning => 2,
                    Severity::Info => 3,
                    Severity::Hint => 4,
                },
                'code' => $d->code,
                'source' => 'kariricode-parser',
            ];
        }

        return $out;
    }
}
