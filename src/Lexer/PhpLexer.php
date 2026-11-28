<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

use KaririCode\Parser\Contract\Lexer;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

// ── PHP Lexer ────────────────────────────────────────────────────────
//
// Generator-backed streaming lexer (SPEC-003 §P2 — Reactive Flow).
// Yields one Token at a time, when the parser's cursor asks for it.
//
// Performance optimizations applied (SPEC-004):
//   GAP-5:  strpos() for inline HTML scanning (ADR-005 §2)
//   GAP-N1: strpos() for block comment scanning (ADR-005 §4)
//   GAP-1:  flushEncapsedSegment() named method (ADR-005 §3)
//
// PHP 8.4 contextual keywords:
//   private(set)/protected(set)/public(set) — compound tokens
//   get/set — context-sensitive (SPEC-002 §2.1)

/**
 * The streaming lexer of PHP 5 to 8.4: tokens() is a generator that yields
 * one token at a time and keeps none, ending with Eof; stream() wraps it in
 * the parser's TokenCursor. PHP 8.4's compound tokens such as `private(set)`
 * are single tokens, and lexical errors are reported as diagnostics.
 *
 * Preconditions: the source starts in inline-HTML mode until the first open
 * tag; fragment() lexes code in PHP mode from an offset.
 *
 * Thread-safety: one stream at a time per instance; the generator holds the
 * lexer's position.
 *
 * Side effects: adds diagnostics to the bag, when one is given.
 *
 * Example:
 *
 *     $cursor = (new PhpLexer())->stream("<?php\necho 'hi';", $bag);
 *
 * References: ADR-005, SPEC-002 §2.1, SPEC-004. ARFA 1.3 P2: streamed, not
 * materialised.
 */
final class PhpLexer implements Lexer
{
    private string $source = '';
    private int $length = 0;
    private int $offset = 0;
    private int $line = 1;
    private int $col = 0;
    private ?DiagnosticBag $bag = null;

    #[\Override]
    public function stream(string $source, ?DiagnosticBag $bag = null): TokenCursor
    {
        return new TokenCursor($this->tokens($source, $bag), $bag);
    }

    // ── Core lexer loop ──────────────────────────────────────────────────

    /**
     * The tokens of $source, Eof last, lexed as they are read.
     *
     * @return \Generator<int, Token, mixed, void>
     */
    public function tokens(string $source, ?DiagnosticBag $bag = null): \Generator
    {
        $this->source = $source;
        $this->length = \strlen($source);
        $this->offset = 0;
        $this->line   = 1;
        $this->col    = 0;
        $this->bag    = $bag;

        // Start in inline-HTML mode until <?php
        yield from $this->scanInlineHtml();
        yield from $this->scanPhp();
    }

    /**
     * Lexes $code in PHP mode from byte $offset, without an open tag.
     * Positions are relative to the start of $code; used for `{$expr}`
     * and `${expr}` inside interpolated strings.
     *
     * @return \Generator<int, Token, mixed, void>
     */
    public function fragment(string $code, int $offset, ?DiagnosticBag $bag = null): \Generator
    {
        $before       = substr($code, 0, $offset);
        $lastNl       = strrpos($before, "\n");
        $this->source = $code;
        $this->length = \strlen($code);
        $this->offset = $offset;
        $this->line   = 1 + substr_count($before, "\n");
        $this->col    = $lastNl === false ? $offset : $offset - $lastNl - 1;
        $this->bag    = $bag;

        yield from $this->scanPhp();
    }

    /** @return \Generator<int, Token, mixed, void> */
    private function scanPhp(): \Generator
    {
        while ($this->offset < $this->length) {
            $start    = $this->offset;
            $startLine = $this->line;
            $startCol  = $this->col;
            $char      = $this->source[$this->offset];

            // Skip whitespace
            if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
                $this->advance();
                if ($char === "\n") {
                    ++$this->line;
                    $this->col = 0;
                }

                continue;
            }

            // Variables
            if ($char === '$') {
                yield $this->scanVariable($start, $startLine, $startCol);

                continue;
            }

            // Numbers
            if ($char >= '0' && $char <= '9') {
                yield $this->scanNumber($start, $startLine, $startCol);

                continue;
            }

            // Identifiers and keywords
            if ($char === '_' || ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z') || $char === '\\' || $char >= "\x80") {
                yield $this->scanIdentifierOrKeyword($start, $startLine, $startCol);

                continue;
            }

            // Strings
            if ($char === '\'' || $char === '"') {
                yield $this->scanString($start, $startLine, $startCol, $char);

                continue;
            }

            // Backtick shell-exec literal (interpolating, like "...")
            if ($char === '`') {
                yield $this->scanString($start, $startLine, $startCol, '`');

                continue;
            }

            // Hash comment (#) or attribute group opener (#[) — PHP 8.0
            if ($char === '#') {
                if ($this->offset + 1 < $this->length && $this->source[$this->offset + 1] === '[') {
                    $this->offset += 2;
                    $this->col    += 2;
                    yield $this->tok(TokenKind::AttributeStart, '#[', $start, $this->offset, $startLine, $startCol);

                    continue;
                }

                $this->scanLineComment(1);

                continue;
            }

            // Heredoc / nowdoc opener: <<<ID, <<<"ID", <<<'ID'
            if ($char === '<' && substr($this->source, $this->offset, 3) === '<<<') {
                $doc = $this->scanHeredoc($start, $startLine, $startCol);

                if ($doc !== null) {
                    yield $doc;

                    continue;
                }
            }

            // Cast operators are single tokens: (int), ( string ), (bool)…
            if ($char === '(') {
                $cast = $this->scanCast($start, $startLine, $startCol);

                if ($cast !== null) {
                    yield $cast;

                    continue;
                }
            }

            // Comments
            if ($char === '/' && $this->offset + 1 < $this->length) {
                $next = $this->source[$this->offset + 1];

                if ($next === '/') {
                    $this->scanLineComment();

                    continue;
                }

                if ($next === '*') {
                    $this->scanBlockComment($start, $startLine, $startCol);

                    continue;
                }
            }

            // Close tag: "?" followed by ">" (switches back to inline HTML)
            if ($char === '?' && $this->offset + 1 < $this->length && $this->source[$this->offset + 1] === '>') {
                $this->offset += 2;
                $this->col    += 2;
                yield $this->tok(TokenKind::CloseTag, '?>', $start, $this->offset, $startLine, $startCol);
                yield from $this->scanInlineHtml();

                continue;
            }

            // Operators and delimiters
            $token = $this->scanOperatorOrDelimiter($start, $startLine, $startCol);

            if ($token !== null) {
                yield $token;

                continue;
            }

            // Unknown character
            $this->advance();
            $hex = strtoupper(dechex(ord($char)));
            $this->emitDiagnostic(
                DiagnosticCode::INVALID_CHARACTER,
                "Invalid character U+{$hex} at {$startLine}:{$startCol}",
                $start,
                $this->offset,
                $startLine,
                $startCol,
            );

            yield $this->tok(TokenKind::Error, $char, $start, $this->offset, $startLine, $startCol);
        }

        yield $this->tok(TokenKind::Eof, '', $this->offset, $this->offset, $this->line, $this->col);
    }

    // ── GAP-5: strpos() for inline HTML (ADR-005 §2) ─────────────────────

    /** @return \Generator<int, Token, mixed, void> */
    private function scanInlineHtml(): \Generator
    {
        if ($this->offset >= $this->length) {
            return;
        }

        $nextTag = strpos($this->source, '<?', $this->offset);
        $end     = $nextTag === false ? $this->length : $nextTag;

        if ($end > $this->offset) {
            $startLine = $this->line;
            $startCol  = $this->col;
            $start     = $this->offset;

            while ($this->offset < $end) {
                if ($this->source[$this->offset] === "\n") {
                    ++$this->line;
                    $this->col = 0;
                } else {
                    ++$this->col;
                }

                ++$this->offset;
            }

            yield $this->tok(
                TokenKind::InlineHtml,
                substr($this->source, $start, $end - $start),
                $start,
                $end,
                $startLine,
                $startCol,
            );
        }

        if ($nextTag !== false) {
            $start     = $this->offset;
            $startLine = $this->line;
            $startCol  = $this->col;

            // Detect <?php vs <?
            if ($this->offset + 5 <= $this->length && substr($this->source, $this->offset, 5) === '<?php') {
                $this->offset += 5;
                $this->col    += 5;
                yield $this->tok(TokenKind::OpenTag, '<?php', $start, $this->offset, $startLine, $startCol);
            } elseif ($this->offset + 2 <= $this->length) {
                $this->offset += 2;
                $this->col    += 2;
                yield $this->tok(TokenKind::OpenTagShort, '<?', $start, $this->offset, $startLine, $startCol);
            }
        }
    }

    // ── Scanner methods ──────────────────────────────────────────────────

    private function scanVariable(int $start, int $startLine, int $startCol): Token
    {
        $this->advance(); // skip $

        while ($this->offset < $this->length) {
            $c = $this->source[$this->offset];

            if ($c === '_' || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9') || $c >= "\x80") {
                $this->advance();
            } else {
                break;
            }
        }

        return $this->tok(
            TokenKind::Variable,
            substr($this->source, $start, $this->offset - $start),
            $start,
            $this->offset,
            $startLine,
            $startCol,
        );
    }

    private function scanNumber(int $start, int $startLine, int $startCol): Token
    {
        $kind = TokenKind::LiteralInteger;

        // Hex: 0x/0X, Octal: 0o/0O, Binary: 0b/0B
        if ($this->source[$start] === '0' && $this->offset < $this->length) {
            // The cursor still sits on the "0": the radix letter is next.
            $prefix = $this->source[$this->offset + 1] ?? '';

            if ($prefix === 'x' || $prefix === 'X') {
                $this->advance();
                $this->advance();
                while ($this->offset < $this->length && (($c = $this->source[$this->offset]) >= '0' && $c <= '9' || ($c >= 'a' && $c <= 'f') || ($c >= 'A' && $c <= 'F') || $c === '_')) {
                    $this->advance();
                }

                return $this->tok($kind, substr($this->source, $start, $this->offset - $start), $start, $this->offset, $startLine, $startCol);
            }

            if ($prefix === 'o' || $prefix === 'O') {
                $this->advance();
                $this->advance();
                while ($this->offset < $this->length && (($c = $this->source[$this->offset]) >= '0' && $c <= '7' || $c === '_')) {
                    $this->advance();
                }

                return $this->tok($kind, substr($this->source, $start, $this->offset - $start), $start, $this->offset, $startLine, $startCol);
            }

            if ($prefix === 'b' || $prefix === 'B') {
                $this->advance();
                $this->advance();
                while ($this->offset < $this->length && (($c = $this->source[$this->offset]) === '0' || $c === '1' || $c === '_')) {
                    $this->advance();
                }

                return $this->tok($kind, substr($this->source, $start, $this->offset - $start), $start, $this->offset, $startLine, $startCol);
            }
        }

        while ($this->offset < $this->length && (($c = $this->source[$this->offset]) >= '0' && $c <= '9' || $c === '_')) {
            $this->advance();
        }

        if ($this->offset < $this->length && $this->source[$this->offset] === '.') {
            $kind = TokenKind::LiteralFloat;
            $this->advance();

            while ($this->offset < $this->length && (($c = $this->source[$this->offset]) >= '0' && $c <= '9' || $c === '_')) {
                $this->advance();
            }
        }

        // Scientific notation
        if ($this->offset < $this->length && ($this->source[$this->offset] === 'e' || $this->source[$this->offset] === 'E')) {
            $kind = TokenKind::LiteralFloat;
            $this->advance();
            $sign = substr($this->source, $this->offset, 1);

            if ($sign === '+' || $sign === '-') {
                $this->advance();
            }

            while ($this->offset < $this->length && (($c = $this->source[$this->offset]) >= '0' && $c <= '9' || $c === '_')) {
                $this->advance();
            }
        }

        return $this->tok(
            $kind,
            substr($this->source, $start, $this->offset - $start),
            $start,
            $this->offset,
            $startLine,
            $startCol,
        );
    }

    private function scanIdentifierOrKeyword(int $start, int $startLine, int $startCol): Token
    {
        while ($this->offset < $this->length) {
            $c = $this->source[$this->offset];

            if ($c === '_' || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9') || $c === '\\' || $c >= "\x80") {
                $this->advance();
            } else {
                break;
            }
        }

        $lexeme = substr($this->source, $start, $this->offset - $start);

        // PHP 8.4 compound tokens: private(set), protected(set), public(set)
        $lc = strtolower($lexeme);

        if (($lc === 'private' || $lc === 'protected' || $lc === 'public')
            && $this->offset + 5 <= $this->length
            && substr($this->source, $this->offset, 5) === '(set)') {
            $this->offset += 5;
            $this->col    += 5;
            $fullLexeme = $lexeme . '(set)';

            $kind = match ($lc) {
                'private'   => TokenKind::KwPrivateSet,
                'protected' => TokenKind::KwProtectedSet,
                default     => TokenKind::KwPublicSet,
            };

            return $this->tok($kind, $fullLexeme, $start, $this->offset, $startLine, $startCol);
        }

        // Check keyword map
        $keyword = KeywordMap::lookup($lexeme);

        if ($keyword !== null) {
            // yield from → KwYieldFrom
            if ($keyword === TokenKind::KwYield
                && $this->offset + 5 <= $this->length
                && strtolower(substr($this->source, $this->offset, 5)) === ' from') {
                $this->offset += 5;
                $this->col    += 5;

                return $this->tok(TokenKind::KwYieldFrom, $lexeme . ' from', $start, $this->offset, $startLine, $startCol);
            }

            return $this->tok($keyword, $lexeme, $start, $this->offset, $startLine, $startCol);
        }

        // Qualified name detection
        $kind = \str_contains($lexeme, '\\')
            ? (\str_starts_with($lexeme, '\\') ? TokenKind::FullyQualifiedName : TokenKind::QualifiedName)
            : TokenKind::Identifier;

        return $this->tok($kind, $lexeme, $start, $this->offset, $startLine, $startCol);
    }

    private function scanString(int $start, int $startLine, int $startCol, string $quote): Token
    {
        $this->advance(); // opening quote

        while ($this->offset < $this->length) {
            $c = $this->source[$this->offset];

            if ($c === '\\') {
                $this->advance();
                if ($this->offset < $this->length) {
                    $this->advance();

                    if ($this->source[$this->offset - 1] === "\n") {
                        ++$this->line;
                        $this->col = 0;
                    }
                }

                continue;
            }

            if ($c === "\n") {
                ++$this->offset;
                ++$this->line;
                $this->col = 0;

                continue;
            }

            if ($c === $quote) {
                $this->advance();

                return $this->tok(
                    $quote === '`' ? TokenKind::LiteralEncapsedString : TokenKind::LiteralString,
                    substr($this->source, $start, $this->offset - $start),
                    $start,
                    $this->offset,
                    $startLine,
                    $startCol,
                );
            }

            $this->advance();
        }

        // Unterminated string
        $this->emitDiagnostic(
            DiagnosticCode::UNTERMINATED_STRING,
            "Unterminated string literal starting at line {$startLine}",
            $start,
            $this->offset,
            $startLine,
            $startCol,
        );

        return $this->tok(
            TokenKind::LiteralString,
            substr($this->source, $start, $this->offset - $start),
            $start,
            $this->offset,
            $startLine,
            $startCol,
        );
    }

    // ── GAP-N1: strpos() for block comments (ADR-005 §4) ─────────────────

    private function scanBlockComment(int $start, int $startLine, int $startCol): void
    {
        $this->offset += 2; // skip /*
        $this->col    += 2;

        $isDoc    = $this->offset < $this->length && $this->source[$this->offset] === '*';
        $closePos = strpos($this->source, '*/', $this->offset);

        if ($closePos === false) {
            // Unterminated block comment
            $segment  = substr($this->source, $this->offset);
            $newlines = substr_count($segment, "\n");
            $this->line += $newlines;
            $this->offset = $this->length;

            $this->emitDiagnostic(
                DiagnosticCode::UNTERMINATED_BLOCK_COMMENT,
                "Unterminated block comment starting at {$startLine}:{$startCol}",
                $start,
                $this->length,
                $startLine,
                $startCol,
            );

            return;
        }

        // Track newlines within the bounded comment body
        while ($this->offset < $closePos) {
            if ($this->source[$this->offset] === "\n") {
                ++$this->line;
                $this->col = 0;
            } else {
                ++$this->col;
            }

            ++$this->offset;
        }

        $this->offset += 2; // consume */
        $this->col    += 2;
    }

    private function scanLineComment(int $prefixLength = 2): void
    {
        $this->offset += $prefixLength;
        $this->col    += $prefixLength;

        // A one-line comment ends at the newline or right before a close
        // tag — php.net/manual/en/language.basic-syntax.comments.php
        while ($this->offset < $this->length) {
            $c = $this->source[$this->offset];

            if ($c === "\n" || ($c === '?' && ($this->source[$this->offset + 1] ?? '') === '>')) {
                break;
            }

            ++$this->offset;
            ++$this->col;
        }
    }

    // ── Casts and heredoc/nowdoc ─────────────────────────────────────────

    private function scanCast(int $start, int $startLine, int $startCol): ?Token
    {
        // Zend scanner: "("{TABS_AND_SPACES}name{TABS_AND_SPACES}")"
        if (preg_match('/\G\([ \t]*([a-zA-Z]+)[ \t]*\)/', $this->source, $m, 0, $this->offset) !== 1) {
            return null;
        }

        $kind = match (strtolower($m[1])) {
            'int', 'integer'   => TokenKind::CastInt,
            'float', 'double'  => TokenKind::CastFloat,
            'string', 'binary' => TokenKind::CastString,
            'bool', 'boolean'  => TokenKind::CastBool,
            'array'            => TokenKind::CastArray,
            'object'           => TokenKind::CastObject,
            'unset'            => TokenKind::CastUnset,
            default            => null,
        };

        if ($kind === null) {
            return null;
        }

        $this->offset += \strlen($m[0]);
        $this->col    += \strlen($m[0]);

        return $this->tok($kind, $m[0], $start, $this->offset, $startLine, $startCol);
    }

    private function scanHeredoc(int $start, int $startLine, int $startCol): ?Token
    {
        $opener = '/\G<<<[ \t]*(["\']?)([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\1\r?\n/';

        if (preg_match($opener, $this->source, $m, 0, $this->offset) !== 1) {
            return null; // not a heredoc — the caller falls through to "<<"
        }

        $label     = $m[2];
        $bodyStart = $this->offset + \strlen($m[0]);

        // PHP 7.3 flexible heredoc: the closing label may be indented and
        // be followed by any non-label character.
        // Ref: wiki.php.net/rfc/flexible_heredoc_nowdoc_syntaxes
        $closer = '/^[ \t]*' . preg_quote($label, '/') . '(?![a-zA-Z0-9_\x80-\xff])/m';

        if (preg_match($closer, $this->source, $close, PREG_OFFSET_CAPTURE, $bodyStart) === 1) {
            $end = $close[0][1] + \strlen($close[0][0]);
        } else {
            $end = $this->length;
            $this->emitDiagnostic(
                DiagnosticCode::UNTERMINATED_HEREDOC,
                "Unterminated heredoc '{$label}' starting at {$startLine}:{$startCol}",
                $start,
                $end,
                $startLine,
                $startCol,
            );
        }

        $lexeme   = substr($this->source, $start, $end - $start);
        $lastNl   = strrpos($lexeme, "\n");
        $this->offset = $end;
        $this->line  += substr_count($lexeme, "\n");
        $this->col    = $lastNl === false ? $this->col + ($end - $start) : $end - ($start + $lastNl + 1);

        // Nowdoc bodies are verbatim; heredoc bodies interpolate.
        $kind = $m[1] === "'" ? TokenKind::LiteralString : TokenKind::LiteralEncapsedString;

        return $this->tok($kind, $lexeme, $start, $end, $startLine, $startCol);
    }

    // ── Operators and delimiters ─────────────────────────────────────────

    private function scanOperatorOrDelimiter(int $start, int $startLine, int $startCol): ?Token
    {
        $c = $this->source[$this->offset];
        $next = $this->offset + 1 < $this->length ? $this->source[$this->offset + 1] : "\0";
        $next2 = $this->offset + 2 < $this->length ? $this->source[$this->offset + 2] : "\0";

        // Three-character operators
        $triple = match (true) {
            $c === '=' && $next === '=' && $next2 === '='  => TokenKind::Identical,
            $c === '!' && $next === '=' && $next2 === '='  => TokenKind::NotIdentical,
            $c === '<' && $next === '=' && $next2 === '>'  => TokenKind::Spaceship,
            $c === '*' && $next === '*' && $next2 === '='  => TokenKind::PowAssign,
            $c === '<' && $next === '<' && $next2 === '='  => TokenKind::ShiftLeftAssign,
            $c === '>' && $next === '>' && $next2 === '='  => TokenKind::ShiftRightAssign,
            $c === '?' && $next === '?' && $next2 === '='  => TokenKind::CoalesceAssign,
            $c === '.' && $next === '.' && $next2 === '.'  => TokenKind::Ellipsis,
            $c === '?' && $next === '-' && $next2 === '>'  => TokenKind::NullsafeArrow,
            default                                         => null,
        };

        if ($triple !== null) {
            $this->offset += 3;
            $this->col    += 3;

            return $this->tok($triple, substr($this->source, $start, 3), $start, $this->offset, $startLine, $startCol);
        }

        // Two-character operators
        $double = match (true) {
            $c === '=' && $next === '='  => TokenKind::Equal,
            $c === '!' && $next === '='  => TokenKind::NotEqual,
            $c === '<' && $next === '='  => TokenKind::LessEqual,
            $c === '>' && $next === '='  => TokenKind::GreaterEqual,
            $c === '+' && $next === '='  => TokenKind::PlusAssign,
            $c === '-' && $next === '='  => TokenKind::MinusAssign,
            $c === '*' && $next === '='  => TokenKind::MulAssign,
            $c === '/' && $next === '='  => TokenKind::DivAssign,
            $c === '%' && $next === '='  => TokenKind::ModAssign,
            $c === '.' && $next === '='  => TokenKind::ConcatAssign,
            $c === '&' && $next === '='  => TokenKind::AndAssign,
            $c === '|' && $next === '='  => TokenKind::OrAssign,
            $c === '^' && $next === '='  => TokenKind::XorAssign,
            $c === '*' && $next === '*'  => TokenKind::Power,
            $c === '<' && $next === '<'  => TokenKind::ShiftLeft,
            $c === '>' && $next === '>'  => TokenKind::ShiftRight,
            $c === '&' && $next === '&'  => TokenKind::BoolAnd,
            $c === '|' && $next === '|'  => TokenKind::BoolOr,
            $c === '?' && $next === '?'  => TokenKind::Coalesce,
            $c === '+' && $next === '+'  => TokenKind::Increment,
            $c === '-' && $next === '-'  => TokenKind::Decrement,
            $c === '-' && $next === '>'  => TokenKind::Arrow,
            $c === '=' && $next === '>'  => TokenKind::DoubleArrow,
            $c === ':' && $next === ':'  => TokenKind::DoubleColon,
            default                       => null,
        };

        if ($double !== null) {
            $this->offset += 2;
            $this->col    += 2;

            return $this->tok($double, substr($this->source, $start, 2), $start, $this->offset, $startLine, $startCol);
        }

        // Single-character operators and delimiters
        $single = match ($c) {
            '+' => TokenKind::Plus,
            '-' => TokenKind::Minus,
            '*' => TokenKind::Asterisk,
            '/' => TokenKind::Slash,
            '%' => TokenKind::Percent,
            '.' => TokenKind::Concat,
            '&' => TokenKind::Ampersand,
            '|' => TokenKind::Pipe,
            '^' => TokenKind::Caret,
            '~' => TokenKind::Tilde,
            '!' => TokenKind::BoolNot,
            '=' => TokenKind::Assign,
            '<' => TokenKind::Less,
            '>' => TokenKind::Greater,
            '@' => TokenKind::At,
            '?' => TokenKind::Question,
            '(' => TokenKind::LeftParen,
            ')' => TokenKind::RightParen,
            '[' => TokenKind::LeftBracket,
            ']' => TokenKind::RightBracket,
            '{' => TokenKind::LeftBrace,
            '}' => TokenKind::RightBrace,
            ';' => TokenKind::Semicolon,
            ',' => TokenKind::Comma,
            ':' => TokenKind::Colon,
            '\\' => TokenKind::Backslash,
            default => null,
        };

        if ($single !== null) {
            $this->advance();

            return $this->tok($single, $c, $start, $this->offset, $startLine, $startCol);
        }

        return null;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function advance(): void
    {
        ++$this->offset;
        ++$this->col;
    }

    private function tok(
        TokenKind $kind,
        string    $lexeme,
        int       $start,
        int       $end,
        int       $startLine,
        int       $startCol,
    ): Token {
        return new Token(
            $kind,
            $lexeme,
            new Span(
                new Position($startLine, $startCol, $start),
                new Position($this->line, $this->col, $end),
            ),
        );
    }

    private function emitDiagnostic(int $code, string $message, int $start, int $end, int $startLine, int $startCol): void
    {
        $this->bag?->error(
            $code,
            PassKind::Lex,
            $message,
            new Span(
                new Position($startLine, $startCol, $start),
                new Position($this->line, $this->col, $end),
            ),
        );
    }
}
