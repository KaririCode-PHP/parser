<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Pratt;

use KaririCode\Parser\Diagnostic\DiagnosticCode;

/**
 * What Zend's scanner rejects inside a string literal, compiled or not: a
 * `\u{…}` escape that does not name a code point, and the indentation of a
 * flexible heredoc or nowdoc (PHP 7.3) that its closing label does not
 * allow. Both are parse errors in Zend.
 *
 * Preconditions: a literal's lexeme as the lexers yield it.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: LiteralRules::problem('"\u{}"', false) returns [9507, the message].
 * References: zend_language_scanner.l, zend_scan_escape_string() and
 * strip_multiline_string_indentation() (php-src).
 *
 * @internal
 */
final class LiteralRules
{
    public const string INVALID_ESCAPE = 'Invalid UTF-8 codepoint escape sequence';

    public const string CODEPOINT_TOO_LARGE = 'Invalid UTF-8 codepoint escape sequence: Codepoint too large';

    public const string MIXED_INDENTATION = 'Invalid indentation - tabs and spaces cannot be mixed';

    private const string HEX_DIGITS = '0123456789abcdefABCDEF';

    private const string LABEL = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    private function __construct() {}

    /**
     * The error of $lexeme, a literal other than a single-quoted string,
     * with its code: a bad `\u{…}` escape (not in a nowdoc), else the
     * indentation of a nowdoc, or of a heredoc no interpolation scan
     * checks ($scanned: StringInterpolation checks it, knowing where its
     * code runs). Null when Zend's scanner accepts it.
     *
     * @return array{int, string}|null
     */
    public static function problem(string $lexeme, bool $scanned): ?array
    {
        $doc    = self::isDoc($lexeme);
        $nowdoc = $doc && \str_contains(\substr(string: $lexeme, offset: 0, length: \strcspn($lexeme, "\n")), "'");
        $escape = $nowdoc || !\str_contains($lexeme, '\\u{') ? null : self::unicodeEscape($lexeme);

        if ($escape !== null) {
            return [DiagnosticCode::INVALID_UNICODE_ESCAPE, $escape];
        }

        $indent = $doc && ($nowdoc || !$scanned) ? self::indentation($lexeme) : null;

        return $indent === null ? null : [DiagnosticCode::INVALID_HEREDOC_INDENTATION, $indent];
    }

    /**
     * The indentation error of $lexeme, a terminated heredoc or nowdoc:
     * the closing label's indentation may not mix spaces and tabs, and each
     * body line that starts in the text, not inside one of the $code spans
     * of an interpolation, starts with that indentation, unless it is a
     * shorter line of blanks. Null when Zend accepts it.
     *
     * @param list<array{int, int}> $code [from, to) offsets of braced interpolations in $lexeme
     */
    public static function indentation(string $lexeme, array $code = []): ?string
    {
        $last = \strrpos($lexeme, "\n");

        if ($last === false || \preg_match(pattern: '/\A[bB]?<<<[ \t]*(["\']?)(' . self::LABEL . ')\1\r?\n/', subject: $lexeme, matches: $m) !== 1) {
            return null;
        }

        $width  = \strspn(string: $lexeme, characters: " \t", offset: $last + 1);
        $indent = \substr(string: $lexeme, offset: $last + 1, length: $width);

        // Unterminated, the lexer reports it; a closing label at the margin allows anything.
        if ($width === 0 || \substr($lexeme, $last + 1 + $width) !== $m[2]) {
            return null;
        }

        if (\str_contains($indent, ' ') && \str_contains($indent, "\t")) {
            return self::MIXED_INDENTATION;
        }

        $start = \strlen($m[0]);

        // No body: the opener's line end is the last one.
        return $last < $start ? null : self::body(lines: \explode("\n", \substr(string: $lexeme, offset: $start, length: $last - $start)), start: $start, indent: $indent, code: $code);
    }

    /**
     * The first `\u{` escape of $lexeme, a double-quoted, backtick or
     * heredoc literal, that names no code point: its message, null if
     * none does. `\u` without a brace stays text, as in Zend; `\u{$` is
     * text before an interpolation.
     */
    private static function unicodeEscape(string $lexeme): ?string
    {
        $offset = 0;

        while (($slash = \strpos(haystack: $lexeme, needle: '\\', offset: $offset)) !== false) {
            [$problem, $offset] = self::escape(lexeme: $lexeme, slash: $slash);

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /** Whether $lexeme is a heredoc or a nowdoc, with Zend's binary prefix or not. */
    private static function isDoc(string $lexeme): bool
    {
        $prefix = $lexeme[0] === 'b' || $lexeme[0] === 'B' ? 1 : 0;

        return \substr(string: $lexeme, offset: $prefix, length: 3) === '<<<';
    }

    /**
     * The `\u{` escape, if any, of the escape at $slash: its problem and
     * where the scan goes on. Any escape takes the byte after the
     * backslash.
     *
     * @return array{?string, int}
     */
    private static function escape(string $lexeme, int $slash): array
    {
        if (\substr(string: $lexeme, offset: $slash + 1, length: 2) !== 'u{' || ($lexeme[$slash + 3] ?? '') === '$') {
            return [null, $slash + 2];
        }

        $digits = \strspn(string: $lexeme, characters: self::HEX_DIGITS, offset: $slash + 3);
        $close  = $slash + 3 + $digits;

        if ($digits === 0 || ($lexeme[$close] ?? '') !== '}') {
            return [self::INVALID_ESCAPE, $close];
        }

        // UTF-8 encodes 21 bits: U+10FFFF at most (RFC 3629).
        return [\hexdec(\substr(string: $lexeme, offset: $slash + 3, length: $digits)) > 0x10FFFF ? self::CODEPOINT_TOO_LARGE : null, $close + 1];
    }

    /**
     * The first error among the body $lines, the first at offset $start of
     * the lexeme, each on the next line.
     *
     * @param list<string>          $lines
     * @param list<array{int, int}> $code
     */
    private static function body(array $lines, int $start, string $indent, array $code): ?string
    {
        foreach ($lines as $text) {
            $problem = self::inCode($start, $code) ? null : self::line(text: $text, indent: $indent);

            if ($problem !== null) {
                return $problem;
            }

            $start += \strlen($text) + 1;
        }

        return null;
    }

    /** The error of a body line, $text without its "\n", which should start with $indent. */
    private static function line(string $text, string $indent): ?string
    {
        $width = \strlen($indent);
        // A line of blanks shorter than the indentation is allowed: "\r" ends one too.
        $text  = \rtrim($text, "\r");

        for ($k = 0; $k < $width && $k < \strlen($text); ++$k) {
            $c = $text[$k];

            if ($c !== ' ' && $c !== "\t") {
                return 'Invalid body indentation level (expecting an indentation level of at least ' . $width . ')';
            }

            if ($c !== $indent[0]) {
                return self::MIXED_INDENTATION;
            }
        }

        return null;
    }

    /** @param list<array{int, int}> $code */
    private static function inCode(int $offset, array $code): bool
    {
        foreach ($code as [$from, $to]) {
            if ($from < $offset && $offset < $to) {
                return true;
            }
        }

        return false;
    }
}
