<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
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
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Integration\LspDiagnosticBridge;
 *
 * $source = "<?php\n\$total = ;";
 * $bag = (new PhpParser())->parse($source)->diagnostics;
 *
 * $first = (new LspDiagnosticBridge())->toLsp($bag, $source)[0];
 *
 * assert($first['range']['start']['line'] === 1);   // LSP counts lines from 0
 * assert($first['severity'] === 1 && $first['source'] === 'kariricode-parser');
 * ```
 *
 * References: LSP 3.17 (Diagnostic, PositionEncodingKind). ARFA 1.3 P4: one
 * protocol adapter.
 *
 * @api
 */
final class LspDiagnosticBridge
{
    /** @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, message: string, severity: int, code: int, source: string}> */
    public function toLsp(DiagnosticBag $bag, string $source, PositionEncoding $encoding = PositionEncoding::Utf16): array
    {
        $items = $bag->all();
        // A clean file has no diagnostics, so its lines are never indexed.
        $lineStarts = $items === [] ? [] : self::lineStarts(source: $source);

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
            $items,
        );
    }

    /** @return non-empty-list<int> byte offset at which each line starts */
    private static function lineStarts(string $source): array
    {
        $lineStarts = [0];
        $offset     = -1;

        while (($offset = strpos(haystack: $source, needle: "\n", offset: $offset + 1)) !== false) {
            $lineStarts[] = $offset + 1;
        }

        return $lineStarts;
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
        $prefix    = substr(string: $source, offset: $lineStart, length: max(0, $p->offset - $lineStart));
        $bytes     = \strlen($prefix);

        $character = match ($encoding) {
            PositionEncoding::Utf8  => $bytes,
            PositionEncoding::Utf32 => $bytes - (int) preg_match_all('/[\x80-\xBF]/', $prefix),
            PositionEncoding::Utf16 => $bytes - (int) preg_match_all('/[\x80-\xBF]/', $prefix) + (int) preg_match_all('/[\xF0-\xF4]/', $prefix),
        };

        return ['line' => $line, 'character' => $character];
    }
}
