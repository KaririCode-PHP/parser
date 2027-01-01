<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Lexer\FragmentContext;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

// ── String Interpolation ─────────────────────────────────────────────
//
// Splits "…", heredoc and `…` literals into decoded literal parts and
// embedded expressions, following the Zend scanner states
// ST_DOUBLE_QUOTES / ST_HEREDOC / ST_BACKQUOTE / ST_VAR_OFFSET:
//   simple  `$a`, `$a[0]`, `$a[-1]`, `$a[key]`, `$a[$k]`, `$a->b`, `$a?->b`
//   curly   `{$expr}`            dollar-brace `${name}`, `${name[e]}`, `${e}`
// A backslash hides the next character from interpolation.
// Ref: php.net/manual/en/language.types.string.php (String interpolation)

/**
 * Splits double-quoted strings, heredocs and backtick literals into decoded
 * literal parts and embedded expressions, following the scanner states of
 * the Zend engine.
 *
 * Preconditions: the token is a string literal as PhpLexer produced it.
 * parse() returns null when the literal embeds nothing; a backtick literal
 * always becomes a shell-exec node.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reports malformed embedded expressions to the bag, when one
 * is given.
 *
 * Example:
 *
 *     $node = (new StringInterpolation(new ExpressionParser()))->parse($token, $bag);
 *
 * References: php.net, "String interpolation";
 * tests/Integration/InterpolationConformanceTest. ARFA 1.3 P1: literal parts
 * decoded once, at parse time.
 *
 * @internal
 */
final class StringInterpolation
{
    private const string LABEL = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    public function __construct(
        private readonly ExpressionParser $expressions,
    ) {}

    public function parse(Token $token, ?DiagnosticBag $bag, ?ResourceBudget $budget = null): ?InterpolatedStringNode
    {
        $layout = self::layout($token->lexeme);

        if ($layout === null) {
            return null;
        }

        [$kind, $bodyStart, $bodyEnd, $indent] = $layout;
        $source  = new InterpolationSource($token->lexeme, $token->span);
        $s       = $token->lexeme;
        [$parts, $code, $litFrom, $i, $hasExpr] = $this->scan(source: $source, layout: $layout, bag: $bag, budget: $budget);

        $this->checkIndentation($token, $kind, $code, $bag);

        if ($i < $bodyEnd) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Interpolation scanner failed to advance', span: $token->span);

            return null;
        }

        // nikic/php-parser models every backtick literal as ShellExec.
        if (!$hasExpr && $kind !== InterpolationKind::ShellExec) {
            return null;
        }

        if ($kind === InterpolationKind::ShellExec) {
            $this->expressions->deprecations->noteBacktick($token->span);
        }

        if ($litFrom < $bodyEnd) {
            self::append($parts, $this->literal($source, $litFrom, $bodyEnd, $kind, $indent, $bodyStart), $budget);
        }

        return new InterpolatedStringNode($kind, $parts, $s, $token->span);
    }

    /**
     * Scan the literal body, preserving the progress and budget checkpoints.
     *
     * @param array{InterpolationKind, int, int, string} $layout
     * @return array{list<Node>, list<array{int, int}>, int, int, bool}
     */
    private function scan(InterpolationSource $source, array $layout, ?DiagnosticBag $bag, ?ResourceBudget $budget): array
    {
        [$kind, $bodyStart, $bodyEnd, $indent] = $layout;
        $s = $source->lexeme;
        $parts   = [];
        $litFrom = $bodyStart;
        $i       = $bodyStart;
        $hasExpr = false;
        $nextCheckpoint = $bodyStart;
        $previous = $bodyStart - 1;
        // Where braced interpolations run: a heredoc line that starts there is code.
        $code = [];

        // Every transition must advance, even without an optional resource budget.
        while ($i < $bodyEnd && $i > $previous) {
            $previous = $i;
            if ($i >= $nextCheckpoint) {
                $budget?->checkpoint($source->span);
                $nextCheckpoint = $i + 1024;
            }

            // Without a budget no checkpoint depends on the scan's steps:
            // skip to the next byte that may start an escape or an expression.
            $i += $budget === null ? \strcspn(string: $s, characters: '\\${', offset: $i, length: $bodyEnd - $i) : 0;

            if ($i >= $bodyEnd) {
                break;
            }

            if ($s[$i] === '\\') {
                $i += 2;

                continue;
            }

            [$expr, $end] = $this->readExpression($source, $i, $bodyEnd, [$bag, $budget]);

            if ($expr === null) {
                ++$i;

                continue;
            }

            if ($litFrom < $i) {
                self::append($parts, $this->literal($source, $litFrom, $i, $kind, $indent, $bodyStart), $budget);
            }

            $budget?->observe($expr);
            $parts[] = $expr;
            $hasExpr = true;
            $code[]  = [$i, $end];
            $i       = $litFrom = $end;
        }

        return [$parts, $code, $litFrom, $i, $hasExpr];
    }

    /**
     * A heredoc's indentation (LiteralRules), the lines that start inside
     * an interpolation's code left out. Other literals have none to check
     * here: a nowdoc has no interpolation.
     *
     * @param list<array{int, int}> $code
     */
    private function checkIndentation(Token $token, InterpolationKind $kind, array $code, ?DiagnosticBag $bag): void
    {
        $problem = $kind === InterpolationKind::Heredoc ? LiteralRules::indentation($token->lexeme, $code) : null;

        if ($problem !== null) {
            $bag?->error(code: DiagnosticCode::INVALID_HEREDOC_INDENTATION, pass: PassKind::Parse, message: $problem, span: $token->span);
        }
    }

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function readExpression(InterpolationSource $token, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $c = $token->lexeme[$i];
        $next = $i + 1 < $bodyEnd ? $token->lexeme[$i + 1] : '';

        return match (true) {
            $c === '$' && self::isLabelStart($next) => $this->simple($token, $i, $bodyEnd, [$bag, $budget]),
            $c === '{' && $next === '$'             => $this->braced($token, $i, $i + 1, $bag, false, $budget),
            $c === '$' && $next === '{'             => $this->braced($token, $i, $i + 2, $bag, true, $budget),
            default                                 => [null, $i],
        };
    }

    // ── Layout: body bounds and heredoc closing indentation ──────────────

    /**
     * The kind and body bounds of a literal, after Zend's binary prefix
     * (`b"…"`, `b<<<`) if it has one.
     *
     * @return array{InterpolationKind, int, int, string}|null
     */
    private static function layout(string $s): ?array
    {
        $prefix = ($s[0] ?? '') === 'b' || ($s[0] ?? '') === 'B' ? 1 : 0;
        $first  = $s[$prefix] ?? '';
        $len    = \strlen($s);

        if ($first === '"' || $first === '`') {
            // The opening quote alone, unterminated, leaves an empty body.
            $end = $s[$len - 1] === $first ? $len - 1 : $len;

            return [$first === '"' ? InterpolationKind::DoubleQuoted : InterpolationKind::ShellExec, $prefix + 1, $end, ''];
        }

        // Nowdoc (<<<'ID') and single-quoted strings never interpolate.
        if (\preg_match(pattern: '/\A[bB]?<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', subject: $s, matches: $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = \strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        \preg_match(pattern: '/\A[ \t]*/', subject: \substr($s, (int) $lastNl + 1), matches: $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function simple(InterpolationSource $t, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $s = $t->lexeme;
        if (\preg_match(pattern: '/\G\$' . self::LABEL . '/', subject: $s, matches: $m, flags: 0, offset: $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token($t, TokenKind::Variable, $i, $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset($t, $j);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            } else {
                // Zend reads an offset after `$name[`: a name, a number or a variable, then `]`.
                $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Expected a name, a number or a variable as the offset of an interpolated variable', span: $this->span($t, $j, $j + 1));
            }
        } elseif (\preg_match(pattern: '/\G(\?->|->)(' . self::LABEL . ')/', subject: $s, matches: $p, flags: 0, offset: $j) === 1) {
            // A name ends before the closing delimiter, which no name takes.
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token($t, $arrow, $j, $j + \strlen($p[1]));
            $tokens[] = $this->token($t, TokenKind::Identifier, $j + \strlen($p[1]), $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        foreach ($tokens as $part) {
            $budget?->chargeToken($part);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget)), $j];
    }

    /**
     * The offset of `$name[`, through its `]`: the lookahead finds the `]`
     * inside the body, as the closing delimiter is never one.
     *
     * @return array{list<Token>, int}|null
     */
    private function varOffset(InterpolationSource $t, int $open): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (\preg_match(pattern: '/\G-?(?:0[xX][0-9a-fA-F]+(?:_[0-9a-fA-F]+)*|0[bB][01]+(?:_[01]+)*|0[oO][0-7]+(?:_[0-7]+)*|[0-9]+(?:_[0-9]+)*)(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->numericOffset($t, $k, $m[0]);
        } elseif (\preg_match(pattern: '/\G' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(kind: TokenKind::LiteralString, lexeme: "'{$m[0]}'", span: $this->span($t, $k, $k + \strlen($m[0])));
        } elseif (\preg_match(pattern: '/\G\$' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->token($t, TokenKind::Variable, $k, $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        return [[$this->token($t, TokenKind::LeftBracket, $open, $open + 1), $inner, $this->token($t, TokenKind::RightBracket, $close, $close + 1)], $close + 1];
    }

    /**
     * Zend's ST_VAR_OFFSET numeric-string token is not an ordinary PHP
     * numeric literal. Only canonical in-range decimal keys become integers.
     * Leading zeros, bases, separators and overflowing decimals stay strings.
     */
    private function numericOffset(InterpolationSource $t, int $from, string $raw): Token
    {
        $span = $this->span($t, $from, $from + \strlen($raw));
        // Round-trip equality rejects leading zeros, non-decimal forms,
        // negative zero and values outside the native integer range.
        $key = (int) $raw;

        return (string) $key === $raw
            ? new Token(kind: TokenKind::LiteralInteger, lexeme: $raw, span: $span)
            : new Token(kind: TokenKind::LiteralString, lexeme: "'{$raw}'", span: $span);
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(InterpolationSource $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace, ?ResourceBudget $budget): array
    {
        // Each failed fragment was reported: what is left of the literal is text
        if ($budget === null && !$t->mayRead()) {
            return [null, $opener];
        }

        [$tokens, $starts, $close] = $this->recoveryFragmentTokens($t, $from, $bag, $budget);

        if ($close === null || $tokens === []) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Unterminated or empty interpolation', span: $this->span($t, $opener, $from));

            return [null, $opener];
        }

        $end  = $close->span->endOffset;

        if (!$dollarBrace) {
            return [$this->expression($tokens, $bag, $budget), $end];
        }

        // Zend's T_STRING_VARNAME: a label right after `${`, right before `[` or `}`.
        $named = $starts[0] === $from && $starts[1] === $starts[0] + \strlen($tokens[0]->lexeme);
        $whole = $this->span($t, $opener, $end);
        $expr  = $this->dollarBrace($tokens, $named, $whole, [$bag, $budget]);
        $this->expressions->deprecations->noteDollarBrace($expr, $whole);

        return [$expr, $end];
    }

    /**
     * Only an unbudgeted retry may skip a lexically proven prefix. A
     * terminal quote still runs through the lexer in the current bag state.
     *
     * @return array{list<Token>, list<int>, ?Token}
     */
    private function recoveryFragmentTokens(InterpolationSource $t, int $from, ?DiagnosticBag $bag, ?ResourceBudget $budget): array
    {
        if ($budget !== null) {
            return $this->fragmentTokens($t, $from, $bag, $budget);
        }

        $tail = $t->unclosedTail($from);
        if ($tail === \strlen($t->lexeme)) {
            return [[], [], null];
        }

        $start  = $tail ?? $from;
        $result = $this->fragmentTokens($t, $start, $bag, null);
        $t->countRead(($result[2]->span->endOffset ?? \strlen($t->lexeme)) - $start);
        if ($result[2] === null) {
            $t->rememberUnclosedSuffix($from);
        }

        return $result;
    }

    /**
     * The tokens of an interpolation's code from $from to the `}` that ends
     * it, shifted to the source; the offset in the literal where each starts,
     * the closing brace's included; the closing brace, null when the code
     * does not end.
     *
     * @return array{list<Token>, list<int>, ?Token}
     */
    private function fragmentTokens(InterpolationSource $t, int $from, ?DiagnosticBag $bag, ?ResourceBudget $budget): array
    {
        $tokens = [];
        $starts = [];
        $depth  = 0;

        $context = new FragmentContext(budget: $budget, checkpointSpan: $t->span, relativeStart: $t->relativePosition($from));
        $origin  = $t->span->start;
        $lexer   = new PhpLexer();

        foreach ($lexer->fragment(code: $t->lexeme, offset: $from, bag: $bag, context: $context) as $tok) {
            $shifted = $this->shift($origin, $tok);
            $budget?->chargeToken($shifted);

            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            $starts[] = $tok->span->startOffset;

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                if ($lexer->halt !== null && !self::isNamed($t, $from, $lexer->halt->endOffset)) {
                    $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Unexpected '__halt_compiler' in interpolation", span: $lexer->halt->translateFrom($origin));
                }

                return [$tokens, $starts, $tok];
            }

            $tokens[] = $shifted;
        }

        return [$tokens, $starts, null];
    }

    /** Whether a label right after `${` ends at $end, right before `[` or `}`: Zend's T_STRING_VARNAME, a name whatever it says. */
    private static function isNamed(InterpolationSource $t, int $from, int $end): bool
    {
        return \preg_match(pattern: '/\G\$\{' . self::LABEL . '(?=[\[}])/', subject: $t->lexeme, matches: $m, flags: 0, offset: \max(0, $from - 2)) === 1
            && $from - 2 + \strlen($m[0]) === $end;
    }

    /**
     * `${name}`, `${name[expr]}` when $named (the label touches `${` and the
     * `[` or `}` after it), otherwise a variable named by an expression. The
     * node spans $whole, `${` to `}`, as nikic positions it; the name inside
     * `${name[expr]}` keeps its own span.
     *
     * @param non-empty-list<Token>                  $tokens
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     */
    private function dollarBrace(array $tokens, bool $named, Span $whole, array $context): Node
    {
        [$bag, $budget] = $context;
        $first = $tokens[0];
        $isName = $named && \preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && \count($tokens) === 1) {
            return new VariableNode('$' . $first->lexeme, $whole);
        }

        if ($isName && $tokens[1]->kind === TokenKind::LeftBracket) {
            $index = $this->expression(\array_slice(array: $tokens, offset: 2, length: -1), $bag, $budget);

            return new ArrayAccessNode(new VariableNode('$' . $first->lexeme, $first->span), $index, $whole);
        }

        // ${expr}  →  variable variable
        $inner = $this->expression($tokens, $bag, $budget);

        return new VariableNode('${…}', $whole, $inner);
    }

    /** @param list<Token> $tokens */
    private function expression(array $tokens, ?DiagnosticBag $bag, ?ResourceBudget $budget): Node
    {
        $cursor = TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget);
        $node   = $this->expressions->parse($cursor);

        if (!$cursor->isAtEnd()) {
            $extra = $cursor->current();
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Unexpected '{$extra->lexeme}' in interpolation", span: $extra->span);
        }

        return $node;
    }

    // ── Literal parts ────────────────────────────────────────────────────

    /**
     * A literal reduced to "" (e.g. heredoc indentation before `{$x}`) is
     * not a part — same as the Zend scanner, which emits no empty string.
     *
     * @param list<Node> $parts
     */
    private static function append(array &$parts, LiteralNode $literal, ?ResourceBudget $budget): void
    {
        if ($literal->value() !== '') {
            $budget?->observe($literal);
            $parts[] = $literal;
        }
    }

    private function literal(InterpolationSource $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = \substr(string: $t->lexeme, offset: $from, length: $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line. Only a part at the body start
        // begins a line: one after an interpolation starts mid-line, as none
        // ends with a line break.
        if ($indent !== '') {
            $raw = self::dedent(raw: $raw, indent: \strlen($indent), startsLine: $from === $bodyStart);
        }

        return new LiteralNode(TokenKind::EncapsedStringPart, self::decode($raw, $kind), $this->span($t, $from, $to));
    }

    /**
     * The value of a string literal that embeds nothing: quoted, heredoc
     * or nowdoc, with a `b` prefix or not.
     *
     * @internal
     */
    public static function literalValue(string $lexeme): string
    {
        $literal = \ltrim($lexeme, 'bB');
        $body    = \substr(string: $literal, offset: 1, length: -1);

        return self::docValue($lexeme) ?? ($literal[0] === '"'
            ? self::decodeDoubleQuoted($body)
            : \strtr($body, ['\\\\' => '\\', "\\'" => "'"]));
    }

    /**
     * The value of the body of a double-quoted string that embeds nothing,
     * its escape sequences decoded.
     *
     * @internal
     */
    public static function decodeDoubleQuoted(string $body): string
    {
        return self::decode($body, InterpolationKind::DoubleQuoted);
    }

    /**
     * The value of a heredoc that embeds nothing, or of a nowdoc: the body
     * without the closing marker's indentation, a heredoc's escapes
     * decoded. Null for any other literal.
     *
     * @internal
     */
    public static function docValue(string $lexeme): ?string
    {
        if (\preg_match(pattern: '/\A[bB]?<<<[ \t]*(["\']?)' . self::LABEL . '\1\r?\n/', subject: $lexeme, matches: $m) !== 1) {
            return null;
        }

        // The lines after the opening one: the last, the closing marker, sets the indentation to remove.
        $lines  = \explode("\n", \substr($lexeme, \strlen($m[0])));
        $indent = \strspn(\array_pop($lines), " \t");
        $body   = self::dedent(raw: \implode("\n", $lines), indent: $indent, startsLine: true);

        // The line break before the closing marker is no part of the value, a CRLF one either.
        if (\str_ends_with($body, "\r")) {
            $body = \substr(string: $body, offset: 0, length: -1);
        }

        return $m[1] === "'" ? $body : self::decode($body, InterpolationKind::Heredoc);
    }

    /**
     * Drops up to $indent spaces or tabs at the start of every line of $raw,
     * the first included when $raw starts a line. A line holding fewer, only
     * whitespace in a valid heredoc, loses them all.
     */
    private static function dedent(string $raw, int $indent, bool $startsLine): string
    {
        $lines = \explode("\n", $raw);

        foreach ($lines as $i => $line) {
            if ($i > 0 || $startsLine) {
                $lines[$i] = \substr($line, \min($indent, \strspn($line, " \t")));
            }
        }

        return \implode("\n", $lines);
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        if (!\str_contains($raw, '\\')) {
            return $raw;
        }

        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) \preg_replace_callback(
            pattern: '/\\\\(?:([nrtvef\\\\$"`])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            callback: static function (array $m) use ($quote): string {
                if ($m[1] !== '') {
                    return match ($m[1]) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f",
                        '\\' => '\\', '$' => '$',
                        default => $m[1] === $quote ? $m[1] : $m[0], // only the active delimiter unescapes
                    };
                }

                if ($m[2] !== '') {
                    return \chr((int) \octdec($m[2]) & 0xFF);
                }

                if ($m[3] !== '') {
                    return \chr((int) \hexdec($m[3]));
                }

                return self::utf8((int) \hexdec($m[4]));
            },
            subject: $raw,
        );
    }

    private static function utf8(int $cp): string
    {
        return match (true) {
            $cp < 0x80    => \chr($cp),
            $cp < 0x800   => \chr(0xC0 | $cp >> 6) . \chr(0x80 | $cp & 0x3F),
            $cp < 0x10000 => \chr(0xE0 | $cp >> 12) . \chr(0x80 | $cp >> 6 & 0x3F) . \chr(0x80 | $cp & 0x3F),
            default       => \chr(0xF0 | $cp >> 18) . \chr(0x80 | $cp >> 12 & 0x3F) . \chr(0x80 | $cp >> 6 & 0x3F) . \chr(0x80 | $cp & 0x3F),
        };
    }

    // ── Position arithmetic (lexeme-relative → absolute) ─────────────────

    private function token(InterpolationSource $t, TokenKind $kind, int $from, int $to): Token
    {
        return new Token(kind: $kind, lexeme: \substr(string: $t->lexeme, offset: $from, length: $to - $from), span: $this->span($t, $from, $to));
    }

    private function shift(Position $origin, Token $relative): Token
    {
        return new Token(kind: $relative->kind, lexeme: $relative->lexeme, span: $relative->span->translateFrom($origin));
    }

    private function span(InterpolationSource $t, int $from, int $to): Span
    {
        return new Span($t->position($from), $t->position($to));
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || \ctype_alpha($c) || $c >= "\x80");
    }
}
