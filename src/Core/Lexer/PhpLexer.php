<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Lexer;

use KaririCode\Parser\Contract\Lexer;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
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
 * Comments are trivia; tokens() records them to a CommentBuffer if given.
 *
 * Preconditions: the source starts in inline-HTML mode until the first open
 * tag; fragment() lexes code in PHP mode from an offset.
 *
 * Thread-safety: one stream at a time per instance; the generator holds the
 * lexer's position.
 *
 * Side effects: adds diagnostics to the bag and comments to the buffer,
 * when given.
 *
 * Example:
 *
 *     $cursor = (new PhpLexer())->stream("<?php\necho 'hi';", $bag);
 *
 * References: ADR-005, ADR-015, SPEC-002 §2.1, SPEC-004. ARFA 1.3 P2:
 * streamed, not materialised.
 *
 * @api
 */
final class PhpLexer implements Lexer
{
    private const string NAME_BYTES = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    private const string DECIMAL_DIGITS = '0123456789';

    /** `<<<` and a label, bare or quoted, then the line break: a heredoc or nowdoc opener. */
    private const string DOC_OPENER = '/\G<<<[ \t]*(["\']?)([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\1\r?\n/';

    /** The digits after `0x`, `0o` and `0b`, by the radix letter. */
    private const array RADIX_DIGITS = [
        'x' => '0123456789abcdefABCDEF', 'X' => '0123456789abcdefABCDEF',
        'o' => '01234567', 'O' => '01234567',
        'b' => '01', 'B' => '01',
    ];

    private const array TRIPLE_OPERATORS = [
        '===' => TokenKind::Identical,
        '!==' => TokenKind::NotIdentical,
        '<=>' => TokenKind::Spaceship,
        '**=' => TokenKind::PowAssign,
        '<<=' => TokenKind::ShiftLeftAssign,
        '>>=' => TokenKind::ShiftRightAssign,
        '??=' => TokenKind::CoalesceAssign,
        '...' => TokenKind::Ellipsis,
        '?->' => TokenKind::NullsafeArrow,
    ];

    private const array DOUBLE_OPERATORS = [
        '==' => TokenKind::Equal,
        '!=' => TokenKind::NotEqual,
        '<>' => TokenKind::NotEqual,
        '<=' => TokenKind::LessEqual,
        '>=' => TokenKind::GreaterEqual,
        '+=' => TokenKind::PlusAssign,
        '-=' => TokenKind::MinusAssign,
        '*=' => TokenKind::MulAssign,
        '/=' => TokenKind::DivAssign,
        '%=' => TokenKind::ModAssign,
        '.=' => TokenKind::ConcatAssign,
        '&=' => TokenKind::AndAssign,
        '|=' => TokenKind::OrAssign,
        '|>' => TokenKind::PipeForward,
        '^=' => TokenKind::XorAssign,
        '**' => TokenKind::Power,
        '<<' => TokenKind::ShiftLeft,
        '>>' => TokenKind::ShiftRight,
        '&&' => TokenKind::BoolAnd,
        '||' => TokenKind::BoolOr,
        '??' => TokenKind::Coalesce,
        '++' => TokenKind::Increment,
        '--' => TokenKind::Decrement,
        '->' => TokenKind::Arrow,
        '=>' => TokenKind::DoubleArrow,
        '::' => TokenKind::DoubleColon,
    ];

    private string $source = '';
    private int $length = 0;
    private int $offset = 0;
    private int $line = 1;
    private int $col = 0;
    private ?DiagnosticBag $bag = null;
    private ?ResourceBudget $budget = null;
    private int $nextCheckpoint = 0;
    private int $stepsUntilCheckpoint = 2048;
    private ?Span $checkpointSpan = null;
    private ?Span $packedSpan = null;
    private ?CommentBuffer $comments = null;

    /**
     * Tokens left before `__halt_compiler` ends the scan, counted as Zend's
     * tokenizer counts them (open tags left out); -1 when none is pending.
     */
    private int $haltIn = -1;
    private TokenKind $lastKind = TokenKind::Eof;

    /** After these, `__halt_compiler` names a member and ends nothing. */
    private const array MEMBER_ACCESS = ['Arrow' => true, 'NullsafeArrow' => true, 'DoubleColon' => true];

    #[\Override]
    public function stream(string $source, ?DiagnosticBag $bag = null): TokenCursor
    {
        return new TokenCursor($this->tokens($source, $bag), $bag);
    }

    // ── Core lexer loop ──────────────────────────────────────────────────

    /**
     * The tokens of $source, Eof last, lexed as they are read. Comments are
     * not tokens; when $comments is given, each one is recorded to it as
     * pending when the lexer passes it, before the token after it is
     * yielded (ADR-015).
     *
     * @return \Generator<int, Token, mixed, void>
     */
    public function tokens(string $source, ?DiagnosticBag $bag = null, ?ResourceBudget $budget = null, ?CommentBuffer $comments = null): \Generator
    {
        $this->source = $source;
        $this->length = \strlen($source);
        $this->offset = 0;
        $this->line   = 1;
        $this->col    = 0;
        $this->bag    = $bag;

        $this->budget = $budget;
        $this->nextCheckpoint = 0;
        $this->checkpointSpan = null;
        $this->comments = $comments;
        $this->haltIn   = -1;
        $this->lastKind = TokenKind::Eof;

        try {
            // Start in inline-HTML mode until <?php
            yield from $this->scanInlineHtml();
            yield from $this->scanPhp();
        } finally {
            $this->source         = '';
            $this->length         = 0;
            $this->bag            = null;
            $this->budget         = null;
            $this->checkpointSpan = null;
            $this->comments       = null;
        }
    }

    /**
     * Lexes $code in PHP mode from byte $offset, without an open tag.
     * Positions are relative to the start of $code; used for `{$expr}`
     * and `${expr}` inside interpolated strings. Budget checkpoints may
     * use the enclosing source span rather than fragment-relative positions.
     *
     * @return \Generator<int, Token, mixed, void>
     *
     * @internal the parser's, for interpolations
     */
    public function fragment(string $code, int $offset, ?DiagnosticBag $bag = null, ?FragmentContext $context = null): \Generator
    {
        $start = $context?->relativeStart;
        if ($start === null) {
            $before = substr(string: $code, offset: 0, length: $offset);
            $lastNl = strrpos($before, "\n");
            $this->line = 1 + substr_count($before, "\n");
            $this->col  = $lastNl === false ? $offset : $offset - $lastNl - 1;
        } else {
            $this->line = $start->line;
            $this->col  = $start->column;
        }

        $this->source = $code;
        $this->length = \strlen($code);
        $this->offset = $offset;
        $this->bag    = $bag;

        $this->budget = $context?->budget;
        // The first checkpoint fires at $offset and resets the step count.
        $this->nextCheckpoint = $offset;
        $this->checkpointSpan = $context?->checkpointSpan;
        $this->haltIn   = -1;
        $this->lastKind = TokenKind::Eof;

        try {
            yield from $this->scanPhp();
        } finally {
            $this->source         = '';
            $this->length         = 0;
            $this->bag            = null;
            $this->budget         = null;
            $this->checkpointSpan = null;
            $this->comments       = null;
        }
    }

    /** @return \Generator<int, Token, mixed, void> */
    private function scanPhp(): \Generator
    {
        while ($this->offset < $this->length && $this->haltIn !== 0) {
            $this->checkpointScan();
            $start    = $this->offset;
            $startLine = $this->line;
            $startCol  = $this->col;
            $char      = $this->source[$this->offset];

            // Skip whitespace
            if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
                if ($char === "\n") {
                    ++$this->offset;
                    ++$this->line;
                    $this->col = 0;
                } elseif ($this->budget === null) {
                    $run           = \strspn(string: $this->source, characters: " \t\r", offset: $this->offset);
                    $this->offset += $run;
                    $this->col    += $run;
                } else {
                    $this->advance();
                }

                continue;
            }

            // Variables
            if ($char === '$') {
                yield $this->scanVariable(start: $start, startLine: $startLine, startCol: $startCol);

                continue;
            }

            // Numbers; `.5` is a float, as PHP's DNUM (`.` then a digit) lexes it
            if (($char >= '0' && $char <= '9') || ($char === '.' && ($this->source[$this->offset + 1] ?? '') >= '0' && ($this->source[$this->offset + 1] ?? '') <= '9')) {
                yield $this->scanNumber(start: $start, startLine: $startLine, startCol: $startCol);

                continue;
            }

            // Zend's binary prefix: `b'…'`, `b"…"`, `b<<<`
            if (($char === 'b' || $char === 'B') && ($binary = $this->scanBinaryString(start: $start, startLine: $startLine, startCol: $startCol)) !== null) {
                yield $binary;

                continue;
            }

            // Identifiers and keywords
            if ($char === '_' || ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z') || $char === '\\' || $char >= "\x80") {
                $previous = $this->lastKind;
                $name     = $this->scanIdentifierOrKeyword(start: $start, startLine: $startLine, startCol: $startCol);

                // Zend stops reading the source three tokens after this.
                if (\strlen($name->lexeme) === 15 && \strcasecmp($name->lexeme, '__halt_compiler') === 0 && !isset(self::MEMBER_ACCESS[$previous->name])) {
                    $this->haltIn = 3;
                }

                yield $name;

                continue;
            }

            // Strings
            if ($char === '\'' || $char === '"') {
                yield $this->scanString(start: $start, startLine: $startLine, startCol: $startCol, quote: $char);

                continue;
            }

            // Backtick shell-exec literal (interpolating, like "...")
            if ($char === '`') {
                yield $this->scanString(start: $start, startLine: $startLine, startCol: $startCol, quote: '`');

                continue;
            }

            // Hash comment (#) or attribute group opener (#[) — PHP 8.0
            if ($char === '#') {
                if ($this->offset + 1 < $this->length && $this->source[$this->offset + 1] === '[') {
                    $this->offset += 2;
                    $this->col    += 2;
                    yield $this->tok(kind: TokenKind::AttributeStart, lexeme: '#[', start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);

                    continue;
                }

                $this->scanLineComment(1);
                $this->noteComment(start: $start, startLine: $startLine, startCol: $startCol);

                continue;
            }

            // Heredoc / nowdoc opener: <<<ID, <<<"ID", <<<'ID'
            if ($char === '<' && substr(string: $this->source, offset: $this->offset, length: 3) === '<<<') {
                $doc = $this->scanHeredoc(start: $start, startLine: $startLine, startCol: $startCol);

                if ($doc !== null) {
                    yield $doc;

                    continue;
                }
            }

            // Cast operators are single tokens: (int), ( string ), (bool)…
            if ($char === '(') {
                $cast = $this->scanCast(start: $start, startLine: $startLine, startCol: $startCol);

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
                    $this->noteComment(start: $start, startLine: $startLine, startCol: $startCol);

                    continue;
                }

                if ($next === '*') {
                    $this->scanBlockComment(start: $start, startLine: $startLine, startCol: $startCol);
                    $this->noteComment(start: $start, startLine: $startLine, startCol: $startCol);

                    continue;
                }
            }

            // Close tag: "?" then ">", and, as in PHP, the one newline right
            // after it (switches back to inline HTML)
            if ($char === '?' && $this->offset + 1 < $this->length && $this->source[$this->offset + 1] === '>') {
                $this->offset += 2;
                $this->col    += 2;
                $this->skipCloseTagNewline();
                yield $this->tok(kind: TokenKind::CloseTag, lexeme: substr(string: $this->source, offset: $start, length: $this->offset - $start), start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);

                if ($this->haltIn !== 0) {
                    yield from $this->scanInlineHtml();
                }

                continue;
            }

            // Operators and delimiters
            $token = $this->scanOperatorOrDelimiter(start: $start, startLine: $startLine, startCol: $startCol);

            if ($token !== null) {
                yield $token;

                continue;
            }

            // Unknown character
            $this->advance();
            $hex = strtoupper(dechex(ord($char)));
            $this->emitDiagnostic(
                code: DiagnosticCode::INVALID_CHARACTER,
                message: "Invalid character U+{$hex}",
                start: $start,
                end: $this->offset,
                startLine: $startLine,
                startCol: $startCol,
            );

            yield $this->tok(kind: TokenKind::Error, lexeme: $char, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

        if ($this->haltIn === 0 && $this->offset < $this->length) {
            yield $this->haltedData();
        }

        yield $this->tok(kind: TokenKind::Eof, lexeme: '', start: $this->offset, end: $this->offset, startLine: $this->line, startCol: $this->col);
    }

    /**
     * The bytes after `__halt_compiler()` and its terminator, which Zend does
     * not scan: one InlineHtml token, as token_get_all() gives them.
     */
    private function haltedData(): Token
    {
        $start     = $this->offset;
        $startLine = $this->line;
        $startCol  = $this->col;
        $data      = substr($this->source, $start);
        $lastNl    = strrpos($data, "\n");

        $this->offset = $this->length;
        $this->line  += substr_count($data, "\n");
        $this->col    = $lastNl === false ? $this->col + \strlen($data) : \strlen($data) - $lastNl - 1;

        return $this->tok(kind: TokenKind::InlineHtml, lexeme: $data, start: $start, end: $this->length, startLine: $startLine, startCol: $startCol);
    }

    // ── GAP-5: strpos() for inline HTML (ADR-005 §2) ─────────────────────

    /** @return \Generator<int, Token, mixed, void> */
    private function scanInlineHtml(): \Generator
    {
        $nextTag = strpos(haystack: $this->source, needle: '<?', offset: $this->offset);
        $end     = $nextTag === false ? $this->length : $nextTag;

        if ($end > $this->offset) {
            $startLine = $this->line;
            $startCol  = $this->col;
            $start     = $this->offset;

            while ($this->offset < $end) {
                $this->checkpointScan();
                if ($this->source[$this->offset] === "\n") {
                    ++$this->line;
                    $this->col = 0;
                } else {
                    ++$this->col;
                }

                ++$this->offset;
            }

            yield $this->tok(
                kind: TokenKind::InlineHtml,
                lexeme: substr(string: $this->source, offset: $start, length: $end - $start),
                start: $start,
                end: $end,
                startLine: $startLine,
                startCol: $startCol,
            );
        }

        if ($nextTag !== false) {
            $start     = $this->offset;
            $startLine = $this->line;
            $startCol  = $this->col;

            // <?php (any case), then <?= (always enabled since PHP 5.4), then <?
            $tag = substr(string: $this->source, offset: $this->offset, length: 5);

            if (strtolower($tag) === '<?php') {
                $this->offset += 5;
                $this->col    += 5;
                yield $this->tok(kind: TokenKind::OpenTag, lexeme: $tag, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
            } elseif (str_starts_with($tag, '<?=')) {
                $this->offset += 3;
                $this->col    += 3;
                yield $this->tok(kind: TokenKind::OpenTagWithEcho, lexeme: '<?=', start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
            } else {
                // strpos() found "<?" here.
                $this->offset += 2;
                $this->col    += 2;
                yield $this->tok(kind: TokenKind::OpenTagShort, lexeme: '<?', start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
            }
        }
    }

    // ── Scanner methods ──────────────────────────────────────────────────

    private function scanVariable(int $start, int $startLine, int $startCol): Token
    {
        $this->advance(); // skip $

        $this->consumeNameBytes(false);

        return $this->tok(
            kind: TokenKind::Variable,
            lexeme: substr(string: $this->source, offset: $start, length: $this->offset - $start),
            start: $start,
            end: $this->offset,
            startLine: $startLine,
            startCol: $startCol,
        );
    }

    /** Scan byte-oriented PHP names without skipping cooperative budget checkpoints. */
    private function consumeNameBytes(bool $qualified): void
    {
        if ($this->budget === null) {
            $mask = $qualified ? self::NAME_BYTES . '\\' : self::NAME_BYTES;
            $length = strspn(string: $this->source, characters: $mask, offset: $this->offset);
            $this->offset += $length;
            $this->col += $length;

            return;
        }

        if ($qualified) {
            $this->consumeQualifiedNameBudgeted();

            return;
        }

        $this->consumeVariableNameBudgeted();
    }

    private function consumeVariableNameBudgeted(): void
    {
        while ($this->offset < $this->length) {
            $this->checkpointScan();
            $c = $this->source[$this->offset];

            if ($c === '_' || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9') || $c >= "\x80") {
                $this->advance();
            } else {
                break;
            }
        }
    }

    private function consumeQualifiedNameBudgeted(): void
    {
        while ($this->offset < $this->length) {
            $this->checkpointScan();
            $c = $this->source[$this->offset];

            if ($c === '\\' || self::isNameByte($c)) {
                $this->advance();
            } else {
                break;
            }
        }
    }

    private static function isNameByte(string $c): bool
    {
        return $c === '_' || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9') || $c >= "\x80";
    }

    /**
     * A number as Zend's scanner reads one: LNUM, DNUM and EXPONENT_DNUM,
     * HNUM, ONUM and BNUM, with `_` only between two digits. `1__0`, `1_`
     * and `0x_1` end before what Zend does not take (`1`, `1`, `0`); `1.`
     * and `.5` are floats, an exponent needs a digit.
     */
    private function scanNumber(int $start, int $startLine, int $startCol): Token
    {
        $radix = $this->radixAt($start);

        if ($radix !== null) {
            $this->advance();
            $this->advance();
            $this->scanDigits($radix);
        }

        $kind = $radix === null ? $this->scanDecimal() : TokenKind::LiteralInteger;

        return $this->tok(
            kind: $kind,
            lexeme: substr(string: $this->source, offset: $start, length: $this->offset - $start),
            start: $start,
            end: $this->offset,
            startLine: $startLine,
            startCol: $startCol,
        );
    }

    /** The digits of the `0x`, `0o` or `0b` at $start, when a digit of the radix follows it; null otherwise. */
    private function radixAt(int $start): ?string
    {
        $digits = $this->source[$start] === '0' ? (self::RADIX_DIGITS[$this->source[$start + 1] ?? ''] ?? null) : null;

        return $digits !== null && \str_contains($digits, $this->source[$start + 2] ?? '_') ? $digits : null;
    }

    /** LNUM, DNUM or EXPONENT_DNUM from the cursor (none of LNUM before the dot of `.5`): the kind scanned. */
    private function scanDecimal(): TokenKind
    {
        $kind = TokenKind::LiteralInteger;
        $this->scanDigits(self::DECIMAL_DIGITS);

        if (($this->source[$this->offset] ?? '') === '.') {
            $kind = TokenKind::LiteralFloat;
            $this->advance();
            $this->scanDigits(self::DECIMAL_DIGITS);
        }

        if ($this->exponentFollows()) {
            $kind = TokenKind::LiteralFloat;
            $this->advance();

            // The sign, if any: exponentFollows() saw a digit after it.
            if (!\str_contains(self::DECIMAL_DIGITS, $this->source[$this->offset])) {
                $this->advance();
            }

            $this->scanDigits(self::DECIMAL_DIGITS);
        }

        return $kind;
    }

    /** At `e` or `E`, then an optional sign and a digit: the exponent of EXPONENT_DNUM. */
    private function exponentFollows(): bool
    {
        $e = $this->source[$this->offset] ?? '';

        if ($e !== 'e' && $e !== 'E') {
            return false;
        }

        $sign = $this->source[$this->offset + 1] ?? '';
        $at   = $sign === '+' || $sign === '-' ? $this->offset + 2 : $this->offset + 1;

        return \str_contains(self::DECIMAL_DIGITS, $this->source[$at] ?? '_');
    }

    /**
     * Digits of one radix and each `_` that stands between two of them; none
     * when the cursor is not on a digit. One checkpoint per byte taken.
     */
    private function scanDigits(string $digits): void
    {
        if (!\str_contains($digits, $this->source[$this->offset] ?? '_')) {
            return;
        }

        while ($this->offset < $this->length) {
            $c = $this->source[$this->offset];

            if (!\str_contains($digits, $c === '_' ? $this->source[$this->offset + 1] ?? '_' : $c)) {
                return;
            }

            $this->checkpointScan();
            $this->advance();
        }
    }

    private function scanIdentifierOrKeyword(int $start, int $startLine, int $startCol): Token
    {
        $this->consumeNameBytes(true);

        $lexeme = substr(string: $this->source, offset: $start, length: $this->offset - $start);

        // PHP 8.4 compound tokens: private(set), protected(set), public(set)
        $lc = strtolower($lexeme);

        if (($lc === 'private' || $lc === 'protected' || $lc === 'public')
            && substr(string: $this->source, offset: $this->offset, length: 5) === '(set)') {
            $this->offset += 5;
            $this->col    += 5;
            $fullLexeme = $lexeme . '(set)';

            $kind = match ($lc) {
                'private'   => TokenKind::KwPrivateSet,
                'protected' => TokenKind::KwProtectedSet,
                default     => TokenKind::KwPublicSet,
            };

            return $this->tok(kind: $kind, lexeme: $fullLexeme, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

        // Check keyword map
        $keyword = KeywordMap::lookup($lexeme);

        if ($keyword !== null) {
            if ($keyword === TokenKind::KwYield && $this->consumeYieldFrom()) {
                return $this->tok(kind: TokenKind::KwYieldFrom, lexeme: substr(string: $this->source, offset: $start, length: $this->offset - $start), start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
            }

            return $this->tok(kind: $keyword, lexeme: $lexeme, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

        // Qualified name detection
        $kind = \str_contains($lexeme, '\\')
            ? (\str_starts_with($lexeme, '\\') ? TokenKind::FullyQualifiedName : TokenKind::QualifiedName)
            : TokenKind::Identifier;

        return $this->tok(kind: $kind, lexeme: $lexeme, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
    }

    /** Zend treats yield + trivia + from as one token only at a word boundary. */
    private function consumeYieldFrom(): bool
    {
        $saved = new Position(line: $this->line, column: $this->col, offset: $this->offset);
        $this->skipYieldTrivia();

        if ($this->offset > $saved->offset && $this->atFromKeyword()) {
            $this->offset += 4;
            $this->col += 4;

            return true;
        }

        // A failed lookahead must leave the original token and trivia intact.
        $this->offset = $saved->offset;
        $this->line = $saved->line;
        $this->col = $saved->column;
        $this->nextCheckpoint = min($this->nextCheckpoint, $saved->offset);

        return false;
    }

    private function atFromKeyword(): bool
    {
        if (strtolower(substr(string: $this->source, offset: $this->offset, length: 4)) !== 'from') {
            return false;
        }

        $next = $this->source[$this->offset + 4] ?? '';

        return preg_match('/[a-zA-Z0-9_\x80-\xff]/', $next) === 0;
    }

    /** Speculative lookahead does not emit diagnostics for incomplete trivia. */
    private function skipYieldTrivia(): void
    {
        while ($this->offset < $this->length) {
            $this->checkpointScan();
            $char = $this->source[$this->offset];
            $pair = substr(string: $this->source, offset: $this->offset, length: 2);

            if (in_array(needle: $char, haystack: [' ', "\t", "\r", "\n"], strict: true)) {
                $this->advance();

                if ($char === "\n") {
                    ++$this->line;
                    $this->col = 0;
                }

                continue;
            }

            if ($pair === '/*' && strpos(haystack: $this->source, needle: '*/', offset: $this->offset + 2) !== false) {
                $this->scanBlockComment(start: $this->offset, startLine: $this->line, startCol: $this->col);

                continue;
            }

            if ($pair === '//' || ($char === '#' && $pair !== '#[')) {
                $this->skipYieldLineComment();

                continue;
            }

            return;
        }
    }

    /** The compound-token lookahead may include close-tag text in a comment. */
    private function skipYieldLineComment(): void
    {
        while ($this->offset < $this->length) {
            $this->checkpointScan();
            $char = $this->source[$this->offset];

            if ($char === "\n" || $char === "\r") {
                return;
            }

            $this->advance();
        }
    }

    /**
     * The string after a `b` or `B` at the cursor, the prefix Zend's scanner
     * accepts before a quote and a heredoc opener and ignores; null, the
     * cursor where it was, when no string follows the letter.
     */
    private function scanBinaryString(int $start, int $startLine, int $startCol): ?Token
    {
        $next = $this->source[$this->offset + 1] ?? '';

        if ($next === '\'' || $next === '"') {
            $this->advance();

            return $this->scanString(start: $start, startLine: $startLine, startCol: $startCol, quote: $next);
        }

        $this->advance();
        $doc = $next === '<' ? $this->scanHeredoc(start: $start, startLine: $startLine, startCol: $startCol) : null;

        if ($doc === null) {
            --$this->offset;
            --$this->col;
        }

        return $doc;
    }

    private function scanString(int $start, int $startLine, int $startCol, string $quote): Token
    {
        $closed = $this->skipQuoted($quote);
        $lexeme = substr(string: $this->source, offset: $start, length: $this->offset - $start);

        if ($closed) {
            return $this->tok(
                kind: $quote === '`' ? TokenKind::LiteralEncapsedString : TokenKind::LiteralString,
                lexeme: $lexeme,
                start: $start,
                end: $this->offset,
                startLine: $startLine,
                startCol: $startCol,
            );
        }

        // Unterminated string
        $this->emitDiagnostic(
            code: DiagnosticCode::UNTERMINATED_STRING,
            message: 'Unterminated string literal',
            start: $start,
            end: $this->offset,
            startLine: $startLine,
            startCol: $startCol,
        );

        return $this->tok(
            kind: TokenKind::LiteralString,
            lexeme: $lexeme,
            start: $start,
            end: $this->offset,
            startLine: $startLine,
            startCol: $startCol,
        );
    }

    /**
     * Consumes a quoted string from its opening quote as Zend's scanner reads
     * it: a backslash takes the byte after it, and in a double-quoted or
     * backtick string `{$` and `${` open an interpolation that runs to its
     * matching `}`. True when the closing quote was found.
     */
    private function skipQuoted(string $quote): bool
    {
        $this->advance(); // opening quote
        $interpolates = $quote !== '\'';
        $stops        = $interpolates ? "\\\n{$quote}{\$" : "\\\n{$quote}";

        while ($this->offset < $this->length) {
            $this->checkpointScan();

            if ($this->budget === null) {
                $run           = \strcspn(string: $this->source, characters: $stops, offset: $this->offset);
                $this->offset += $run;
                $this->col    += $run;

                if ($this->offset >= $this->length) {
                    return false;
                }
            }

            $c = $this->source[$this->offset];

            if ($c === '\\' || $c === "\n") {
                $this->skipEscapeOrNewline();

                continue;
            }

            if ($c === $quote) {
                $this->advance();

                return true;
            }

            if ($interpolates && $this->opensInterpolation($c)) {
                $this->skipInterpolation();

                continue;
            }

            $this->advance();
        }

        return false;
    }

    /** At `{$` or `${`, where an interpolating string opens an interpolation. */
    private function opensInterpolation(string $c): bool
    {
        $next = $this->source[$this->offset + 1] ?? '';

        return ($c === '{' && $next === '$') || ($c === '$' && $next === '{');
    }

    /** A backslash and the byte it escapes, or a line break. */
    private function skipEscapeOrNewline(): void
    {
        if ($this->source[$this->offset] === "\n") {
            ++$this->offset;
            ++$this->line;
            $this->col = 0;

            return;
        }

        $this->advance();

        if ($this->offset < $this->length) {
            $this->advance();

            if ($this->source[$this->offset - 1] === "\n") {
                ++$this->line;
                $this->col = 0;
            }
        }
    }

    /**
     * From `{$` or `${` to just after the matching `}`: code in which
     * strings, heredocs, their own interpolations, comments and braces nest,
     * as Zend scans a script.
     */
    private function skipInterpolation(): void
    {
        $this->enterInterpolation();
        $this->skipContexts([1]);
    }

    /**
     * Scans until the contexts on the stack all end; true if they do before
     * the end of the source. The nesting lives on this stack, not on calls:
     * an int is the brace depth of code, a quote a string, `*` a block
     * comment, "\n" a line comment, `<` and a label a heredoc body, `<'`
     * and a label a nowdoc body.
     *
     * @param non-empty-list<int|string> $contexts
     */
    private function skipContexts(array $contexts): bool
    {
        while ($contexts !== [] && $this->offset < $this->length) {
            $this->checkpointScan();
            $top = $contexts[\array_key_last($contexts)];

            if ($this->source[$this->offset] === "\n") {
                $this->skipEscapeOrNewline();

                if ($top === "\n") {
                    \array_pop($contexts);
                }

                continue;
            }

            match (true) {
                \is_int($top)   => $this->codeStep($contexts, $top),
                $top === '*'    => $this->blockCommentStep($contexts),
                $top === "\n"   => $this->lineCommentStep(),
                $top[0] === '<' => $this->docStep($contexts, $top),
                default         => $this->stringStep($contexts, $top),
            };
        }

        return $contexts === [];
    }

    /** Advances across a line comment inside interpolated code. */
    private function lineCommentStep(): void
    {
        if (!$this->skipRun("\n")) {
            $this->advance();
        }
    }

    /** Skips bytes not in $stops when unbudgeted; true if the cursor advanced. */
    private function skipRun(string $stops): bool
    {
        if ($this->budget !== null) {
            return false;
        }

        $run = \strcspn(string: $this->source, characters: $stops, offset: $this->offset);

        if ($run === 0) {
            return false;
        }

        $this->offset += $run;
        $this->col    += $run;

        return true;
    }

    /**
     * A step in a heredoc or nowdoc body: its closing label where a line
     * starts, otherwise the text up to a line break, an escape or an
     * interpolation in one move, or that one byte (two for an escape).
     *
     * @param list<int|string> $contexts
     */
    private function docStep(array &$contexts, string $doc): void
    {
        $nowdoc = $doc[1] === '\'';

        if ($this->source[$this->offset - 1] === "\n" && ($closer = $this->closingLabelAt(substr($doc, $nowdoc ? 2 : 1))) > 0) {
            \array_pop($contexts);
            $this->offset += $closer;
            $this->col    += $closer;

            return;
        }

        $text = strcspn(string: $this->source, characters: $nowdoc ? "\n" : "\n\\{\$", offset: $this->offset);

        if ($text > 0) {
            $this->offset += $text;
            $this->col    += $text;

            return;
        }

        $c = $this->source[$this->offset];

        if ($c === '\\') {
            // An escape takes the byte after it, unless it ends the line (Zend's heredoc scan).
            $this->advance();

            if (($this->source[$this->offset] ?? "\n") !== "\n") {
                $this->advance();
            }

            return;
        }

        if ($this->opensInterpolation($c)) {
            $this->enterInterpolation();
            $contexts[] = 1;

            return;
        }

        $this->advance();
    }

    /** The length of a closing label for $label at the cursor (indent included); 0 if none is there. */
    private function closingLabelAt(string $label): int
    {
        // A label is made of label bytes only (DOC_OPENER): nothing to quote.
        return preg_match(pattern: '/\G[ \t]*' . $label . '(?![a-zA-Z0-9_\x80-\xff])/', subject: $this->source, matches: $m, flags: 0, offset: $this->offset) === 1
            ? \strlen($m[0])
            : 0;
    }

    /** Consumes the `{` of `{$`, or all of `${`: the code starts after it. */
    private function enterInterpolation(): void
    {
        if ($this->source[$this->offset] === '$') {
            $this->advance();
        }

        $this->advance();
    }

    /**
     * One byte of interpolated code, two for a block comment opener.
     *
     * @param list<int|string> $contexts
     */
    private function codeStep(array &$contexts, int $depth): void
    {
        if ($this->skipRun("\n<\"'`/#{}")) {
            return;
        }

        $c = $this->source[$this->offset];

        if ($c === '<' && $this->openDocContext($contexts)) {
            return;
        }

        $opened = $this->contextOpenedAt($c);

        if ($opened !== null) {
            $contexts[] = $opened;

            if ($opened === '*') {
                $this->advance();
            }
        } elseif ($c === '{' || $c === '}') {
            // The code's depth is the top of the stack: replace it, or end the code at 0.
            \array_pop($contexts);
            $depth += $c === '{' ? 1 : -1;

            if ($depth > 0) {
                $contexts[] = $depth;
            }
        }

        $this->advance();
    }

    /**
     * Opens a heredoc or nowdoc context at the current `<` if one starts here.
     *
     * @param list<int|string> $contexts
     */
    private function openDocContext(array &$contexts): bool
    {
        if (preg_match(pattern: self::DOC_OPENER, subject: $this->source, matches: $m, flags: 0, offset: $this->offset) !== 1) {
            return false;
        }

        $contexts[]   = ($m[1] === '\'' ? "<'" : '<') . $m[2];
        $header       = \strlen(rtrim($m[0], "\r\n"));
        $this->offset += $header;
        $this->col    += $header;

        return true;
    }

    /** The context a byte of interpolated code opens: a comment, or a nested string. */
    private function contextOpenedAt(string $c): ?string
    {
        $next = $this->source[$this->offset + 1] ?? '';

        return match ($c) {
            '"', '\'', '`' => $c,
            '/'            => $next === '*' ? '*' : ($next === '/' ? "\n" : null),
            '#'            => $next === '[' ? null : "\n",
            default        => null,
        };
    }

    /**
     * One byte of a block comment in interpolated code, two for its end.
     *
     * @param list<int|string> $contexts
     */
    private function blockCommentStep(array &$contexts): void
    {
        if ($this->skipRun("\n*")) {
            return;
        }

        if ($this->source[$this->offset] === '*' && ($this->source[$this->offset + 1] ?? '') === '/') {
            \array_pop($contexts);
            $this->advance();
        }

        $this->advance();
    }

    /**
     * One byte of a string nested in interpolated code, two for an escape
     * or a `${` that opens an interpolation of its own.
     *
     * @param list<int|string> $contexts
     */
    private function stringStep(array &$contexts, string $quote): void
    {
        if ($this->skipRun($quote === '\'' ? "\\\n'" : "\\\n{$quote}{\$")) {
            return;
        }

        $c = $this->source[$this->offset];

        if ($c === '\\') {
            $this->skipEscapeOrNewline();

            return;
        }

        if ($quote !== '\'' && $this->opensInterpolation($c)) {
            $this->enterInterpolation();
            $contexts[] = 1;

            return;
        }

        if ($c === $quote) {
            \array_pop($contexts);
        }

        $this->advance();
    }

    // ── GAP-N1: strpos() for block comments (ADR-005 §4) ─────────────────

    private function scanBlockComment(int $start, int $startLine, int $startCol): void
    {
        $this->offset += 2; // skip /*
        $this->col    += 2;

        $closePos = strpos(haystack: $this->source, needle: '*/', offset: $this->offset);

        if ($closePos === false) {
            // Unterminated block comment
            $segment  = substr($this->source, $this->offset);
            $newlines = substr_count($segment, "\n");
            $this->line += $newlines;
            $lastNewline = strrpos($segment, "\n");
            $this->col = $lastNewline === false
                ? $this->col + strlen($segment)
                : strlen($segment) - $lastNewline - 1;
            $this->offset = $this->length;

            $this->emitDiagnostic(
                code: DiagnosticCode::UNTERMINATED_BLOCK_COMMENT,
                message: 'Unterminated block comment',
                start: $start,
                end: $this->length,
                startLine: $startLine,
                startCol: $startCol,
            );

            return;
        }

        // Track newlines within the bounded comment body
        if ($this->budget === null) {
            $len      = $closePos - $this->offset;
            $newlines = \substr_count(haystack: $this->source, needle: "\n", offset: $this->offset, length: $len);

            if ($newlines === 0) {
                $this->col += $len;
            } else {
                $this->line += $newlines;
                $lastNl      = \strrpos(haystack: $this->source, needle: "\n", offset: $closePos - 1 - $this->length);
                $this->col   = $closePos - (int) $lastNl - 1;
            }

            $this->offset = $closePos;
        } else {
            while ($this->offset < $closePos) {
                $this->checkpointScan();
                if ($this->source[$this->offset] === "\n") {
                    ++$this->line;
                    $this->col = 0;
                } else {
                    ++$this->col;
                }

                ++$this->offset;
            }
        }

        $this->offset += 2; // consume */
        $this->col    += 2;
    }

    /** Records the comment the lexer has just passed, from $start to the current offset. */
    private function noteComment(int $start, int $startLine, int $startCol): void
    {
        $this->comments?->record(
            start: $start,
            text: \substr(string: $this->source, offset: $start, length: $this->offset - $start),
            line: $startLine,
            column: $startCol,
        );
    }

    private function scanLineComment(int $prefixLength = 2): void
    {
        $this->offset += $prefixLength;
        $this->col    += $prefixLength;

        // A one-line comment ends before a line break ("\n" or "\r", as the
        // Zend scanner stops) or right before a close tag —
        // php.net/manual/en/language.basic-syntax.comments.php
        while ($this->offset < $this->length) {
            $this->checkpointScan();

            if ($this->budget === null) {
                $run           = \strcspn(string: $this->source, characters: "\n\r?", offset: $this->offset);
                $this->offset += $run;
                $this->col    += $run;

                if ($this->offset >= $this->length) {
                    break;
                }
            }

            $c = $this->source[$this->offset];

            if ($c === "\n" || $c === "\r" || ($c === '?' && ($this->source[$this->offset + 1] ?? '') === '>')) {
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
        if (preg_match(pattern: '/\G\([ \t]*([a-zA-Z]+)[ \t]*\)/', subject: $this->source, matches: $m, flags: 0, offset: $this->offset) !== 1) {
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
            'void'             => TokenKind::CastVoid,
            // Zend's scanner refuses it in parser mode; read on as `(float)`.
            'real'             => TokenKind::CastFloat,
            default            => null,
        };

        if ($kind === null) {
            return null;
        }

        if ($kind === TokenKind::CastFloat && \strtolower($m[1]) === 'real') {
            $this->emitDiagnostic(code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'The (real) cast has been removed, use (float) instead', start: $start, end: $start + \strlen($m[0]), startLine: $startLine, startCol: $startCol);
        }

        $this->offset += \strlen($m[0]);
        $this->col    += \strlen($m[0]);

        return $this->tok(kind: $kind, lexeme: $m[0], start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
    }

    private function scanHeredoc(int $start, int $startLine, int $startCol): ?Token
    {
        if (preg_match(pattern: self::DOC_OPENER, subject: $this->source, matches: $m, flags: 0, offset: $this->offset) !== 1) {
            return null; // not a heredoc — the caller falls through to "<<"
        }

        $label     = $m[2];
        $bodyStart = $this->offset + \strlen($m[0]);
        $end       = $m[1] === '\'' ? $this->nowdocEnd($label, $bodyStart) : $this->heredocEnd($label, $bodyStart);

        if ($end === null) {
            $end = $this->length;
            $this->emitDiagnostic(
                code: DiagnosticCode::UNTERMINATED_HEREDOC,
                message: "Unterminated heredoc '{$label}'",
                start: $start,
                end: $end,
                startLine: $startLine,
                startCol: $startCol,
            );
        }

        $lexeme   = substr(string: $this->source, offset: $start, length: $end - $start);
        $lastNl   = strrpos($lexeme, "\n");
        \assert($lastNl !== false); // the opener ends with a line break, which strrpos() cannot know (E-077).
        $this->offset = $end;
        $this->line  += substr_count($lexeme, "\n");
        $this->col    = $end - ($start + $lastNl + 1);

        // Nowdoc bodies are verbatim; heredoc bodies interpolate.
        $kind = $m[1] === "'" ? TokenKind::LiteralString : TokenKind::LiteralEncapsedString;

        return $this->tok(kind: $kind, lexeme: $lexeme, start: $start, end: $end, startLine: $startLine, startCol: $startCol);
    }

    /**
     * The end of a nowdoc's closing label: the first line that starts with
     * the label, indented or not and followed by a byte no label takes
     * (PHP 7.3 flexible syntax, wiki.php.net/rfc/flexible_heredoc_nowdoc_syntaxes).
     */
    private function nowdocEnd(string $label, int $bodyStart): ?int
    {
        // A label is made of label bytes only: nothing to quote.
        $closer = '/^[ \t]*' . $label . '(?![a-zA-Z0-9_\x80-\xff])/m';

        return preg_match(pattern: $closer, subject: $this->source, matches: $close, flags: PREG_OFFSET_CAPTURE, offset: $bodyStart) === 1
            ? $close[0][1] + \strlen($close[0][0])
            : null;
    }

    /**
     * The end of a heredoc's closing label, found as Zend finds it: where a
     * line of text starts, so a label on a line of an interpolation's code,
     * or of a heredoc nested there, ends nothing. The cursor and the line
     * count come back to where they were.
     */
    private function heredocEnd(string $label, int $bodyStart): ?int
    {
        [$offset, $line, $col] = [$this->offset, $this->line, $this->col];
        // The body starts the line after the opener, where its checkpoints are.
        $this->offset = $bodyStart;
        $this->line   = $line + 1;
        $this->col    = 0;
        $closed       = $this->skipContexts(['<' . $label]);
        $end          = $this->offset;
        [$this->offset, $this->line, $this->col] = [$offset, $line, $col];

        return $closed ? $end : null;
    }

    // ── Operators and delimiters ─────────────────────────────────────────

    private function scanOperatorOrDelimiter(int $start, int $startLine, int $startCol): ?Token
    {
        $c = $this->source[$start];
        $delimiter = match ($c) {
            ';'  => TokenKind::Semicolon,
            ','  => TokenKind::Comma,
            '('  => TokenKind::LeftParen,
            ')'  => TokenKind::RightParen,
            '{'  => TokenKind::LeftBrace,
            '}'  => TokenKind::RightBrace,
            '['  => TokenKind::LeftBracket,
            ']'  => TokenKind::RightBracket,
            '~'  => TokenKind::Tilde,
            '@'  => TokenKind::At,
            default => null,
        };

        if ($delimiter !== null) {
            $this->advance();

            return $this->tok(kind: $delimiter, lexeme: $c, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

        $lexeme = substr(string: $this->source, offset: $start, length: 3);
        $kind = self::TRIPLE_OPERATORS[$lexeme] ?? null;

        if ($kind === null) {
            $lexeme = substr(string: $lexeme, offset: 0, length: 2);
            $kind = self::DOUBLE_OPERATORS[$lexeme] ?? null;
        }

        if ($kind !== null) {
            $length = strlen($lexeme);
            $this->offset += $length;
            $this->col += $length;

            return $this->tok(kind: $kind, lexeme: $lexeme, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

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
            '!' => TokenKind::BoolNot,
            '=' => TokenKind::Assign,
            '<' => TokenKind::Less,
            '>' => TokenKind::Greater,
            '?' => TokenKind::Question,
            ':' => TokenKind::Colon,
            default => null,
        };

        if ($single !== null) {
            $this->advance();

            return $this->tok(kind: $single, lexeme: $c, start: $start, end: $this->offset, startLine: $startLine, startCol: $startCol);
        }

        return null;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** PHP's T_CLOSE_TAG ends with an optional "\n", "\r\n" or "\r". */
    private function skipCloseTagNewline(): void
    {
        $next = $this->source[$this->offset] ?? '';

        if ($next === "\r") {
            $this->advance();
            $next = $this->source[$this->offset] ?? '';
        }

        if ($next === "\n") {
            ++$this->offset;
            ++$this->line;
            $this->col = 0;
        }
    }

    private function checkpointScan(): void
    {
        if ($this->budget === null) {
            return;
        }

        // Work checkpoints must also fire when a scanner revisits bytes.
        if ($this->offset < $this->nextCheckpoint && --$this->stepsUntilCheckpoint > 0) {
            return;
        }

        $this->nextCheckpoint = $this->offset + 1024;
        $this->stepsUntilCheckpoint = 2048;
        $position = new Position(line: $this->line, column: $this->col, offset: $this->offset);
        $this->budget->checkpoint($this->checkpointSpan ?? new Span($position, $position));
    }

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
        if ($this->haltIn > 0 && $kind !== TokenKind::OpenTag) {
            --$this->haltIn;
        }

        $this->lastKind = $kind;

        $packed = Span::pack(startLine: $startLine, startCol: $startCol, endLine: $this->line, endCol: $this->col);
        $span   = $packed !== null
            ? ($this->packedSpan ??= Span::blankPacked())->overPacked(start: $start, end: $end, packed: $packed)
            : new Span(
                new Position(line: $startLine, column: $startCol, offset: $start),
                new Position(line: $this->line, column: $this->col, offset: $end),
            );

        return new Token(kind: $kind, lexeme: $lexeme, span: $span);
    }

    private function emitDiagnostic(int $code, string $message, int $start, int $end, int $startLine, int $startCol): void
    {
        $this->bag?->error(
            code: $code,
            pass: PassKind::Lex,
            message: $message,
            span: new Span(
                new Position(line: $startLine, column: $startCol, offset: $start),
                new Position(line: $this->line, column: $this->col, offset: $end),
            ),
        );
    }
}
