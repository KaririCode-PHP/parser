<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Pratt;

use KaririCode\Parser\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\AST\Expr\InterpolatedStringNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\FragmentContext;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Token\TokenCursor;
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
        $s       = $token->lexeme;
        $parts   = [];
        $litFrom = $bodyStart;
        $i       = $bodyStart;
        $hasExpr = false;
        $nextCheckpoint = $bodyStart;
        $previous = $bodyStart - 1;

        // Every transition must advance, even without an optional resource budget.
        while ($i < $bodyEnd && $i > $previous) {
            $previous = $i;
            if ($i >= $nextCheckpoint) {
                $budget?->checkpoint($token->span);
                $nextCheckpoint = $i + 1024;
            }

            if ($s[$i] === '\\') {
                $i += 2;

                continue;
            }

            [$expr, $end] = $this->readExpression($token, $i, $bodyEnd, $bag, $budget);

            if ($expr === null) {
                ++$i;

                continue;
            }

            if ($litFrom < $i) {
                self::append(parts: $parts, literal: $this->literal(t: $token, from: $litFrom, to: $i, kind: $kind, indent: $indent, bodyStart: $bodyStart), budget: $budget);
            }

            $budget?->observe($expr);
            $parts[] = $expr;
            $hasExpr = true;
            $i       = $litFrom = $end;
        }

        if ($i < $bodyEnd) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Interpolation scanner failed to advance', span: $token->span);

            return null;
        }

        // nikic/php-parser models every backtick literal as ShellExec.
        if (!$hasExpr && $kind !== InterpolationKind::ShellExec) {
            return null;
        }

        if ($litFrom < $bodyEnd) {
            self::append(parts: $parts, literal: $this->literal(t: $token, from: $litFrom, to: $bodyEnd, kind: $kind, indent: $indent, bodyStart: $bodyStart), budget: $budget);
        }

        return new InterpolatedStringNode(interpolationKind: $kind, parts: $parts, raw: $s, nodeSpan: $token->span);
    }

    /** @return array{?Node, int} */
    private function readExpression(Token $token, int $i, int $bodyEnd, ?DiagnosticBag $bag, ?ResourceBudget $budget): array
    {
        $c = $token->lexeme[$i];
        $next = $i + 1 < $bodyEnd ? $token->lexeme[$i + 1] : '';

        return match (true) {
            $c === ' and heredoc closing indentation ──────────────

    /** @return array{InterpolationKind, int, int, string}|null */
    private static function layout(string $s): ?array
    {
        $first = $s[0] ?? '';
        $len   = \strlen($s);

        if ($first === '"' || $first === '`') {
            $end = $len >= 2 && $s[$len - 1] === $first ? $len - 1 : $len;

            return [$first === '"' ? InterpolationKind::DoubleQuoted : InterpolationKind::ShellExec, 1, $end, ''];
        }

        // Nowdoc (<<<'ID') and single-quoted strings never interpolate.
        if (preg_match(pattern: '/\A<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', subject: $s, matches: $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        preg_match(pattern: '/\A[ \t]*/', subject: substr($s, (int) $lastNl + 1), matches: $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function simple(Token $t, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $s = $t->lexeme;
        if (preg_match(pattern: '/\G\$' . self::LABEL . '/', subject: $s, matches: $m, flags: 0, offset: $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token(t: $t, kind: TokenKind::Variable, from: $i, to: $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset(t: $t, open: $j, bodyEnd: $bodyEnd);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            }
        } elseif (preg_match(pattern: '/\G(\?->|->)(' . self::LABEL . ')/', subject: $s, matches: $p, flags: 0, offset: $j) === 1 && $j + \strlen($p[0]) <= $bodyEnd) {
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token(t: $t, kind: $arrow, from: $j, to: $j + \strlen($p[1]));
            $tokens[] = $this->token(t: $t, kind: TokenKind::Identifier, from: $j + \strlen($p[1]), to: $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        foreach ($tokens as $part) {
            $budget?->chargeToken($part);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget)), $j];
    }

    /** @return array{list<Token>, int}|null */
    private function varOffset(Token $t, int $open, int $bodyEnd): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (preg_match(pattern: '/\G-?(?:0[xX][0-9a-fA-F]+(?:_[0-9a-fA-F]+)*|0[bB][01]+(?:_[01]+)*|0[oO][0-7]+(?:_[0-7]+)*|[0-9]+(?:_[0-9]+)*)(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->numericOffset(t: $t, from: $k, raw: $m[0]);
        } elseif (preg_match(pattern: '/\G' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(kind: TokenKind::LiteralString, lexeme: "'{$m[0]}'", span: $this->span(t: $t, from: $k, to: $k + \strlen($m[0])));
        } elseif (preg_match(pattern: '/\G\$' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->token(t: $t, kind: TokenKind::Variable, from: $k, to: $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        if ($close >= $bodyEnd) {
            return null;
        }

        return [[$this->token(t: $t, kind: TokenKind::LeftBracket, from: $open, to: $open + 1), $inner, $this->token(t: $t, kind: TokenKind::RightBracket, from: $close, to: $close + 1)], $close + 1];
    }

    /**
     * Zend's ST_VAR_OFFSET numeric-string token is not an ordinary PHP
     * numeric literal. Only canonical in-range decimal keys become integers.
     * Leading zeros, bases, separators and overflowing decimals stay strings.
     */
    private function numericOffset(Token $t, int $from, string $raw): Token
    {
        $span = $this->span(t: $t, from: $from, to: $from + \strlen($raw));
        // Round-trip equality rejects leading zeros, non-decimal forms,
        // negative zero and values outside the native integer range.
        $key = (int) $raw;

        return (string) $key === $raw
            ? new Token(kind: TokenKind::LiteralInteger, lexeme: $raw, span: $span)
            : new Token(kind: TokenKind::LiteralString, lexeme: "'{$raw}'", span: $span);
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(Token $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace, ?ResourceBudget $budget): array
    {
        $tokens = [];
        $depth  = 0;
        $close  = null;

        foreach ((new PhpLexer())->fragment(code: $t->lexeme, offset: $from, bag: $bag, context: new FragmentContext($budget, $t->span)) as $tok) {
            $shifted = $this->shift($t, $tok);
            $budget?->chargeToken($shifted);

            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                $close = $tok;

                break;
            }

            $tokens[] = $shifted;
        }

        if ($close === null || $tokens === []) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Unterminated or empty interpolation', span: $this->span(t: $t, from: $opener, to: $from));

            return [null, $opener];
        }

        $end  = $close->span->end->offset;
        $expr = $dollarBrace ? $this->dollarBrace(tokens: $tokens, bag: $bag, budget: $budget) : $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return [$expr, $end];
    }

    /** @param non-empty-list<Token> $tokens */
    private function dollarBrace(array $tokens, ?DiagnosticBag $bag, ?ResourceBudget $budget): Node
    {
        $first = $tokens[0];
        $isName = preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && (\count($tokens) === 1 || $tokens[1]->kind === TokenKind::LeftBracket)) {
            $variable = new VariableNode('$' . $first->lexeme, $first->span);

            if (\count($tokens) === 1) {
                return $variable;
            }

            $index = $this->expression(tokens: \array_slice(array: $tokens, offset: 2, length: -1), bag: $bag, budget: $budget);

            $last = $tokens[array_key_last($tokens)];

            return new ArrayAccessNode(array: $variable, index: $index, nodeSpan: Span::merge($first->span, $last->span));
        }

        // ${expr}  →  variable variable
        $inner = $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return new VariableNode(name: '${…}', nodeSpan: $inner->span(), nameExpression: $inner);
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

    private function literal(Token $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = substr(string: $t->lexeme, offset: $from, length: $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line.
        if ($indent !== '') {
            $n   = \strlen($indent);
            $raw = (string) preg_replace(pattern: '/(?<=\n)[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);

            if ($from === $bodyStart || $t->lexeme[$from - 1] === "\n") {
                $raw = (string) preg_replace(pattern: '/\A[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);
            }
        }

        return new LiteralNode(literalKind: TokenKind::EncapsedStringPart, value: self::decode($raw, $kind), nodeSpan: $this->span(t: $t, from: $from, to: $to));
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) preg_replace_callback(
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
                    return \chr((int) octdec($m[2]) & 0xFF);
                }

                if ($m[3] !== '') {
                    return \chr((int) hexdec($m[3]));
                }

                return self::utf8((int) hexdec($m[4]));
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

    private function token(Token $t, TokenKind $kind, int $from, int $to): Token
    {
        return new Token(kind: $kind, lexeme: substr(string: $t->lexeme, offset: $from, length: $to - $from), span: $this->span(t: $t, from: $from, to: $to));
    }

    private function shift(Token $t, Token $relative): Token
    {
        return new Token(kind: $relative->kind, lexeme: $relative->lexeme, span: $this->span(t: $t, from: $relative->span->start->offset, to: $relative->span->end->offset));
    }

    private function span(Token $t, int $from, int $to): Span
    {
        return new Span($this->position($t, $from), $this->position($t, $to));
    }

    private function position(Token $t, int $rel): Position
    {
        $before = substr(string: $t->lexeme, offset: 0, length: $rel);
        $lines  = substr_count($before, "\n");
        $start  = $t->span->start;

        if ($lines === 0) {
            return new Position(line: $start->line, column: $start->column + $rel, offset: $start->offset + $rel);
        }

        return new Position(line: $start->line + $lines, column: $rel - (int) strrpos($before, "\n") - 1, offset: $start->offset + $rel);
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || ctype_alpha($c) || $c >= "\x80");
    }
}
 && self::isLabelStart($next) => $this->simple(t: $token, i: $i, bodyEnd: $bodyEnd, context: [$bag, $budget]),
            $c === '{' && $next === ' and heredoc closing indentation ──────────────

    /** @return array{InterpolationKind, int, int, string}|null */
    private static function layout(string $s): ?array
    {
        $first = $s[0] ?? '';
        $len   = \strlen($s);

        if ($first === '"' || $first === '`') {
            $end = $len >= 2 && $s[$len - 1] === $first ? $len - 1 : $len;

            return [$first === '"' ? InterpolationKind::DoubleQuoted : InterpolationKind::ShellExec, 1, $end, ''];
        }

        // Nowdoc (<<<'ID') and single-quoted strings never interpolate.
        if (preg_match(pattern: '/\A<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', subject: $s, matches: $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        preg_match(pattern: '/\A[ \t]*/', subject: substr($s, (int) $lastNl + 1), matches: $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function simple(Token $t, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $s = $t->lexeme;
        if (preg_match(pattern: '/\G\$' . self::LABEL . '/', subject: $s, matches: $m, flags: 0, offset: $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token(t: $t, kind: TokenKind::Variable, from: $i, to: $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset(t: $t, open: $j, bodyEnd: $bodyEnd);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            }
        } elseif (preg_match(pattern: '/\G(\?->|->)(' . self::LABEL . ')/', subject: $s, matches: $p, flags: 0, offset: $j) === 1 && $j + \strlen($p[0]) <= $bodyEnd) {
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token(t: $t, kind: $arrow, from: $j, to: $j + \strlen($p[1]));
            $tokens[] = $this->token(t: $t, kind: TokenKind::Identifier, from: $j + \strlen($p[1]), to: $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        foreach ($tokens as $part) {
            $budget?->chargeToken($part);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget)), $j];
    }

    /** @return array{list<Token>, int}|null */
    private function varOffset(Token $t, int $open, int $bodyEnd): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (preg_match(pattern: '/\G-?(?:0[xX][0-9a-fA-F]+(?:_[0-9a-fA-F]+)*|0[bB][01]+(?:_[01]+)*|0[oO][0-7]+(?:_[0-7]+)*|[0-9]+(?:_[0-9]+)*)(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->numericOffset(t: $t, from: $k, raw: $m[0]);
        } elseif (preg_match(pattern: '/\G' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(kind: TokenKind::LiteralString, lexeme: "'{$m[0]}'", span: $this->span(t: $t, from: $k, to: $k + \strlen($m[0])));
        } elseif (preg_match(pattern: '/\G\$' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->token(t: $t, kind: TokenKind::Variable, from: $k, to: $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        if ($close >= $bodyEnd) {
            return null;
        }

        return [[$this->token(t: $t, kind: TokenKind::LeftBracket, from: $open, to: $open + 1), $inner, $this->token(t: $t, kind: TokenKind::RightBracket, from: $close, to: $close + 1)], $close + 1];
    }

    /**
     * Zend's ST_VAR_OFFSET numeric-string token is not an ordinary PHP
     * numeric literal. Only canonical in-range decimal keys become integers.
     * Leading zeros, bases, separators and overflowing decimals stay strings.
     */
    private function numericOffset(Token $t, int $from, string $raw): Token
    {
        $span = $this->span(t: $t, from: $from, to: $from + \strlen($raw));
        // Round-trip equality rejects leading zeros, non-decimal forms,
        // negative zero and values outside the native integer range.
        $key = (int) $raw;

        return (string) $key === $raw
            ? new Token(kind: TokenKind::LiteralInteger, lexeme: $raw, span: $span)
            : new Token(kind: TokenKind::LiteralString, lexeme: "'{$raw}'", span: $span);
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(Token $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace, ?ResourceBudget $budget): array
    {
        $tokens = [];
        $depth  = 0;
        $close  = null;

        foreach ((new PhpLexer())->fragment(code: $t->lexeme, offset: $from, bag: $bag, context: new FragmentContext($budget, $t->span)) as $tok) {
            $shifted = $this->shift($t, $tok);
            $budget?->chargeToken($shifted);

            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                $close = $tok;

                break;
            }

            $tokens[] = $shifted;
        }

        if ($close === null || $tokens === []) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Unterminated or empty interpolation', span: $this->span(t: $t, from: $opener, to: $from));

            return [null, $opener];
        }

        $end  = $close->span->end->offset;
        $expr = $dollarBrace ? $this->dollarBrace(tokens: $tokens, bag: $bag, budget: $budget) : $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return [$expr, $end];
    }

    /** @param non-empty-list<Token> $tokens */
    private function dollarBrace(array $tokens, ?DiagnosticBag $bag, ?ResourceBudget $budget): Node
    {
        $first = $tokens[0];
        $isName = preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && (\count($tokens) === 1 || $tokens[1]->kind === TokenKind::LeftBracket)) {
            $variable = new VariableNode('$' . $first->lexeme, $first->span);

            if (\count($tokens) === 1) {
                return $variable;
            }

            $index = $this->expression(tokens: \array_slice(array: $tokens, offset: 2, length: -1), bag: $bag, budget: $budget);

            $last = $tokens[array_key_last($tokens)];

            return new ArrayAccessNode(array: $variable, index: $index, nodeSpan: Span::merge($first->span, $last->span));
        }

        // ${expr}  →  variable variable
        $inner = $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return new VariableNode(name: '${…}', nodeSpan: $inner->span(), nameExpression: $inner);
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

    private function literal(Token $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = substr(string: $t->lexeme, offset: $from, length: $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line.
        if ($indent !== '') {
            $n   = \strlen($indent);
            $raw = (string) preg_replace(pattern: '/(?<=\n)[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);

            if ($from === $bodyStart || $t->lexeme[$from - 1] === "\n") {
                $raw = (string) preg_replace(pattern: '/\A[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);
            }
        }

        return new LiteralNode(literalKind: TokenKind::EncapsedStringPart, value: self::decode($raw, $kind), nodeSpan: $this->span(t: $t, from: $from, to: $to));
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) preg_replace_callback(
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
                    return \chr((int) octdec($m[2]) & 0xFF);
                }

                if ($m[3] !== '') {
                    return \chr((int) hexdec($m[3]));
                }

                return self::utf8((int) hexdec($m[4]));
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

    private function token(Token $t, TokenKind $kind, int $from, int $to): Token
    {
        return new Token(kind: $kind, lexeme: substr(string: $t->lexeme, offset: $from, length: $to - $from), span: $this->span(t: $t, from: $from, to: $to));
    }

    private function shift(Token $t, Token $relative): Token
    {
        return new Token(kind: $relative->kind, lexeme: $relative->lexeme, span: $this->span(t: $t, from: $relative->span->start->offset, to: $relative->span->end->offset));
    }

    private function span(Token $t, int $from, int $to): Span
    {
        return new Span($this->position($t, $from), $this->position($t, $to));
    }

    private function position(Token $t, int $rel): Position
    {
        $before = substr(string: $t->lexeme, offset: 0, length: $rel);
        $lines  = substr_count($before, "\n");
        $start  = $t->span->start;

        if ($lines === 0) {
            return new Position(line: $start->line, column: $start->column + $rel, offset: $start->offset + $rel);
        }

        return new Position(line: $start->line + $lines, column: $rel - (int) strrpos($before, "\n") - 1, offset: $start->offset + $rel);
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || ctype_alpha($c) || $c >= "\x80");
    }
}
             => $this->braced(t: $token, opener: $i, from: $i + 1, bag: $bag, dollarBrace: false, budget: $budget),
            $c === ' and heredoc closing indentation ──────────────

    /** @return array{InterpolationKind, int, int, string}|null */
    private static function layout(string $s): ?array
    {
        $first = $s[0] ?? '';
        $len   = \strlen($s);

        if ($first === '"' || $first === '`') {
            $end = $len >= 2 && $s[$len - 1] === $first ? $len - 1 : $len;

            return [$first === '"' ? InterpolationKind::DoubleQuoted : InterpolationKind::ShellExec, 1, $end, ''];
        }

        // Nowdoc (<<<'ID') and single-quoted strings never interpolate.
        if (preg_match(pattern: '/\A<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', subject: $s, matches: $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        preg_match(pattern: '/\A[ \t]*/', subject: substr($s, (int) $lastNl + 1), matches: $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function simple(Token $t, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $s = $t->lexeme;
        if (preg_match(pattern: '/\G\$' . self::LABEL . '/', subject: $s, matches: $m, flags: 0, offset: $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token(t: $t, kind: TokenKind::Variable, from: $i, to: $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset(t: $t, open: $j, bodyEnd: $bodyEnd);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            }
        } elseif (preg_match(pattern: '/\G(\?->|->)(' . self::LABEL . ')/', subject: $s, matches: $p, flags: 0, offset: $j) === 1 && $j + \strlen($p[0]) <= $bodyEnd) {
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token(t: $t, kind: $arrow, from: $j, to: $j + \strlen($p[1]));
            $tokens[] = $this->token(t: $t, kind: TokenKind::Identifier, from: $j + \strlen($p[1]), to: $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        foreach ($tokens as $part) {
            $budget?->chargeToken($part);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget)), $j];
    }

    /** @return array{list<Token>, int}|null */
    private function varOffset(Token $t, int $open, int $bodyEnd): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (preg_match(pattern: '/\G-?(?:0[xX][0-9a-fA-F]+(?:_[0-9a-fA-F]+)*|0[bB][01]+(?:_[01]+)*|0[oO][0-7]+(?:_[0-7]+)*|[0-9]+(?:_[0-9]+)*)(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->numericOffset(t: $t, from: $k, raw: $m[0]);
        } elseif (preg_match(pattern: '/\G' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(kind: TokenKind::LiteralString, lexeme: "'{$m[0]}'", span: $this->span(t: $t, from: $k, to: $k + \strlen($m[0])));
        } elseif (preg_match(pattern: '/\G\$' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->token(t: $t, kind: TokenKind::Variable, from: $k, to: $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        if ($close >= $bodyEnd) {
            return null;
        }

        return [[$this->token(t: $t, kind: TokenKind::LeftBracket, from: $open, to: $open + 1), $inner, $this->token(t: $t, kind: TokenKind::RightBracket, from: $close, to: $close + 1)], $close + 1];
    }

    /**
     * Zend's ST_VAR_OFFSET numeric-string token is not an ordinary PHP
     * numeric literal. Only canonical in-range decimal keys become integers.
     * Leading zeros, bases, separators and overflowing decimals stay strings.
     */
    private function numericOffset(Token $t, int $from, string $raw): Token
    {
        $span = $this->span(t: $t, from: $from, to: $from + \strlen($raw));
        // Round-trip equality rejects leading zeros, non-decimal forms,
        // negative zero and values outside the native integer range.
        $key = (int) $raw;

        return (string) $key === $raw
            ? new Token(kind: TokenKind::LiteralInteger, lexeme: $raw, span: $span)
            : new Token(kind: TokenKind::LiteralString, lexeme: "'{$raw}'", span: $span);
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(Token $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace, ?ResourceBudget $budget): array
    {
        $tokens = [];
        $depth  = 0;
        $close  = null;

        foreach ((new PhpLexer())->fragment(code: $t->lexeme, offset: $from, bag: $bag, context: new FragmentContext($budget, $t->span)) as $tok) {
            $shifted = $this->shift($t, $tok);
            $budget?->chargeToken($shifted);

            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                $close = $tok;

                break;
            }

            $tokens[] = $shifted;
        }

        if ($close === null || $tokens === []) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Unterminated or empty interpolation', span: $this->span(t: $t, from: $opener, to: $from));

            return [null, $opener];
        }

        $end  = $close->span->end->offset;
        $expr = $dollarBrace ? $this->dollarBrace(tokens: $tokens, bag: $bag, budget: $budget) : $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return [$expr, $end];
    }

    /** @param non-empty-list<Token> $tokens */
    private function dollarBrace(array $tokens, ?DiagnosticBag $bag, ?ResourceBudget $budget): Node
    {
        $first = $tokens[0];
        $isName = preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && (\count($tokens) === 1 || $tokens[1]->kind === TokenKind::LeftBracket)) {
            $variable = new VariableNode('$' . $first->lexeme, $first->span);

            if (\count($tokens) === 1) {
                return $variable;
            }

            $index = $this->expression(tokens: \array_slice(array: $tokens, offset: 2, length: -1), bag: $bag, budget: $budget);

            $last = $tokens[array_key_last($tokens)];

            return new ArrayAccessNode(array: $variable, index: $index, nodeSpan: Span::merge($first->span, $last->span));
        }

        // ${expr}  →  variable variable
        $inner = $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return new VariableNode(name: '${…}', nodeSpan: $inner->span(), nameExpression: $inner);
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

    private function literal(Token $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = substr(string: $t->lexeme, offset: $from, length: $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line.
        if ($indent !== '') {
            $n   = \strlen($indent);
            $raw = (string) preg_replace(pattern: '/(?<=\n)[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);

            if ($from === $bodyStart || $t->lexeme[$from - 1] === "\n") {
                $raw = (string) preg_replace(pattern: '/\A[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);
            }
        }

        return new LiteralNode(literalKind: TokenKind::EncapsedStringPart, value: self::decode($raw, $kind), nodeSpan: $this->span(t: $t, from: $from, to: $to));
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) preg_replace_callback(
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
                    return \chr((int) octdec($m[2]) & 0xFF);
                }

                if ($m[3] !== '') {
                    return \chr((int) hexdec($m[3]));
                }

                return self::utf8((int) hexdec($m[4]));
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

    private function token(Token $t, TokenKind $kind, int $from, int $to): Token
    {
        return new Token(kind: $kind, lexeme: substr(string: $t->lexeme, offset: $from, length: $to - $from), span: $this->span(t: $t, from: $from, to: $to));
    }

    private function shift(Token $t, Token $relative): Token
    {
        return new Token(kind: $relative->kind, lexeme: $relative->lexeme, span: $this->span(t: $t, from: $relative->span->start->offset, to: $relative->span->end->offset));
    }

    private function span(Token $t, int $from, int $to): Span
    {
        return new Span($this->position($t, $from), $this->position($t, $to));
    }

    private function position(Token $t, int $rel): Position
    {
        $before = substr(string: $t->lexeme, offset: 0, length: $rel);
        $lines  = substr_count($before, "\n");
        $start  = $t->span->start;

        if ($lines === 0) {
            return new Position(line: $start->line, column: $start->column + $rel, offset: $start->offset + $rel);
        }

        return new Position(line: $start->line + $lines, column: $rel - (int) strrpos($before, "\n") - 1, offset: $start->offset + $rel);
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || ctype_alpha($c) || $c >= "\x80");
    }
}
 && $next === '{'             => $this->braced(t: $token, opener: $i, from: $i + 2, bag: $bag, dollarBrace: true, budget: $budget),
            default                                 => [null, $i],
        };
    }

    // ── Layout: body bounds and heredoc closing indentation ──────────────

    /** @return array{InterpolationKind, int, int, string}|null */
    private static function layout(string $s): ?array
    {
        $first = $s[0] ?? '';
        $len   = \strlen($s);

        if ($first === '"' || $first === '`') {
            $end = $len >= 2 && $s[$len - 1] === $first ? $len - 1 : $len;

            return [$first === '"' ? InterpolationKind::DoubleQuoted : InterpolationKind::ShellExec, 1, $end, ''];
        }

        // Nowdoc (<<<'ID') and single-quoted strings never interpolate.
        if (preg_match(pattern: '/\A<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', subject: $s, matches: $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        preg_match(pattern: '/\A[ \t]*/', subject: substr($s, (int) $lastNl + 1), matches: $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /**
     * @param array{?DiagnosticBag, ?ResourceBudget} $context
     * @return array{?Node, int}
     */
    private function simple(Token $t, int $i, int $bodyEnd, array $context): array
    {
        [$bag, $budget] = $context;
        $s = $t->lexeme;
        if (preg_match(pattern: '/\G\$' . self::LABEL . '/', subject: $s, matches: $m, flags: 0, offset: $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token(t: $t, kind: TokenKind::Variable, from: $i, to: $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset(t: $t, open: $j, bodyEnd: $bodyEnd);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            }
        } elseif (preg_match(pattern: '/\G(\?->|->)(' . self::LABEL . ')/', subject: $s, matches: $p, flags: 0, offset: $j) === 1 && $j + \strlen($p[0]) <= $bodyEnd) {
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token(t: $t, kind: $arrow, from: $j, to: $j + \strlen($p[1]));
            $tokens[] = $this->token(t: $t, kind: TokenKind::Identifier, from: $j + \strlen($p[1]), to: $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        foreach ($tokens as $part) {
            $budget?->chargeToken($part);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens(tokens: $tokens, bag: $bag, budget: $budget)), $j];
    }

    /** @return array{list<Token>, int}|null */
    private function varOffset(Token $t, int $open, int $bodyEnd): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (preg_match(pattern: '/\G-?(?:0[xX][0-9a-fA-F]+(?:_[0-9a-fA-F]+)*|0[bB][01]+(?:_[01]+)*|0[oO][0-7]+(?:_[0-7]+)*|[0-9]+(?:_[0-9]+)*)(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->numericOffset(t: $t, from: $k, raw: $m[0]);
        } elseif (preg_match(pattern: '/\G' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(kind: TokenKind::LiteralString, lexeme: "'{$m[0]}'", span: $this->span(t: $t, from: $k, to: $k + \strlen($m[0])));
        } elseif (preg_match(pattern: '/\G\$' . self::LABEL . '(?=\])/', subject: $s, matches: $m, flags: 0, offset: $k) === 1) {
            $inner = $this->token(t: $t, kind: TokenKind::Variable, from: $k, to: $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        if ($close >= $bodyEnd) {
            return null;
        }

        return [[$this->token(t: $t, kind: TokenKind::LeftBracket, from: $open, to: $open + 1), $inner, $this->token(t: $t, kind: TokenKind::RightBracket, from: $close, to: $close + 1)], $close + 1];
    }

    /**
     * Zend's ST_VAR_OFFSET numeric-string token is not an ordinary PHP
     * numeric literal. Only canonical in-range decimal keys become integers.
     * Leading zeros, bases, separators and overflowing decimals stay strings.
     */
    private function numericOffset(Token $t, int $from, string $raw): Token
    {
        $span = $this->span(t: $t, from: $from, to: $from + \strlen($raw));
        // Round-trip equality rejects leading zeros, non-decimal forms,
        // negative zero and values outside the native integer range.
        $key = (int) $raw;

        return (string) $key === $raw
            ? new Token(kind: TokenKind::LiteralInteger, lexeme: $raw, span: $span)
            : new Token(kind: TokenKind::LiteralString, lexeme: "'{$raw}'", span: $span);
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(Token $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace, ?ResourceBudget $budget): array
    {
        $tokens = [];
        $depth  = 0;
        $close  = null;

        foreach ((new PhpLexer())->fragment(code: $t->lexeme, offset: $from, bag: $bag, context: new FragmentContext($budget, $t->span)) as $tok) {
            $shifted = $this->shift($t, $tok);
            $budget?->chargeToken($shifted);

            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                $close = $tok;

                break;
            }

            $tokens[] = $shifted;
        }

        if ($close === null || $tokens === []) {
            $bag?->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Unterminated or empty interpolation', span: $this->span(t: $t, from: $opener, to: $from));

            return [null, $opener];
        }

        $end  = $close->span->end->offset;
        $expr = $dollarBrace ? $this->dollarBrace(tokens: $tokens, bag: $bag, budget: $budget) : $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return [$expr, $end];
    }

    /** @param non-empty-list<Token> $tokens */
    private function dollarBrace(array $tokens, ?DiagnosticBag $bag, ?ResourceBudget $budget): Node
    {
        $first = $tokens[0];
        $isName = preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && (\count($tokens) === 1 || $tokens[1]->kind === TokenKind::LeftBracket)) {
            $variable = new VariableNode('$' . $first->lexeme, $first->span);

            if (\count($tokens) === 1) {
                return $variable;
            }

            $index = $this->expression(tokens: \array_slice(array: $tokens, offset: 2, length: -1), bag: $bag, budget: $budget);

            $last = $tokens[array_key_last($tokens)];

            return new ArrayAccessNode(array: $variable, index: $index, nodeSpan: Span::merge($first->span, $last->span));
        }

        // ${expr}  →  variable variable
        $inner = $this->expression(tokens: $tokens, bag: $bag, budget: $budget);

        return new VariableNode(name: '${…}', nodeSpan: $inner->span(), nameExpression: $inner);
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

    private function literal(Token $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = substr(string: $t->lexeme, offset: $from, length: $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line.
        if ($indent !== '') {
            $n   = \strlen($indent);
            $raw = (string) preg_replace(pattern: '/(?<=\n)[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);

            if ($from === $bodyStart || $t->lexeme[$from - 1] === "\n") {
                $raw = (string) preg_replace(pattern: '/\A[ \t]{0,' . $n . '}/', replacement: '', subject: $raw);
            }
        }

        return new LiteralNode(literalKind: TokenKind::EncapsedStringPart, value: self::decode($raw, $kind), nodeSpan: $this->span(t: $t, from: $from, to: $to));
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) preg_replace_callback(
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
                    return \chr((int) octdec($m[2]) & 0xFF);
                }

                if ($m[3] !== '') {
                    return \chr((int) hexdec($m[3]));
                }

                return self::utf8((int) hexdec($m[4]));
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

    private function token(Token $t, TokenKind $kind, int $from, int $to): Token
    {
        return new Token(kind: $kind, lexeme: substr(string: $t->lexeme, offset: $from, length: $to - $from), span: $this->span(t: $t, from: $from, to: $to));
    }

    private function shift(Token $t, Token $relative): Token
    {
        return new Token(kind: $relative->kind, lexeme: $relative->lexeme, span: $this->span(t: $t, from: $relative->span->start->offset, to: $relative->span->end->offset));
    }

    private function span(Token $t, int $from, int $to): Span
    {
        return new Span($this->position($t, $from), $this->position($t, $to));
    }

    private function position(Token $t, int $rel): Position
    {
        $before = substr(string: $t->lexeme, offset: 0, length: $rel);
        $lines  = substr_count($before, "\n");
        $start  = $t->span->start;

        if ($lines === 0) {
            return new Position(line: $start->line, column: $start->column + $rel, offset: $start->offset + $rel);
        }

        return new Position(line: $start->line + $lines, column: $rel - (int) strrpos($before, "\n") - 1, offset: $start->offset + $rel);
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || ctype_alpha($c) || $c >= "\x80");
    }
}
