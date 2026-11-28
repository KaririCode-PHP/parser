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
use KaririCode\Parser\Lexer\PhpLexer;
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
 * tests/Conformance/InterpolationConformanceTest. ARFA 1.3 P1: literal parts
 * decoded once, at parse time.
 */
final class StringInterpolation
{
    private const string LABEL = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    public function __construct(
        private readonly ExpressionParser $expressions,
    ) {}

    public function parse(Token $token, ?DiagnosticBag $bag): ?InterpolatedStringNode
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

        while ($i < $bodyEnd) {
            $c    = $s[$i];
            $next = $i + 1 < $bodyEnd ? $s[$i + 1] : '';

            if ($c === '\\') {
                $i += 2;

                continue;
            }

            [$expr, $end] = match (true) {
                $c === '$' && self::isLabelStart($next) => $this->simple($token, $i, $bodyEnd, $bag),
                $c === '{' && $next === '$'             => $this->braced($token, $i, $i + 1, $bag, false),
                $c === '$' && $next === '{'             => $this->braced($token, $i, $i + 2, $bag, true),
                default                                 => [null, $i],
            };

            if ($expr === null) {
                ++$i;

                continue;
            }

            if ($litFrom < $i) {
                $parts = self::append($parts, $this->literal($token, $litFrom, $i, $kind, $indent, $bodyStart));
            }

            $parts[] = $expr;
            $hasExpr = true;
            $i       = $litFrom = $end;
        }

        if ($litFrom < $bodyEnd) {
            $parts = self::append($parts, $this->literal($token, $litFrom, $bodyEnd, $kind, $indent, $bodyStart));
        }

        // nikic/php-parser models every backtick literal as ShellExec.
        if (!$hasExpr && $kind !== InterpolationKind::ShellExec) {
            return null;
        }

        return new InterpolatedStringNode($kind, $parts, $s, $token->span);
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
        if (preg_match('/\A<<<[ \t]*("?)' . self::LABEL . '\1\r?\n/', $s, $m) !== 1) {
            return null;
        }

        $bodyStart = \strlen($m[0]);
        $lastNl    = strrpos($s, "\n");
        $bodyEnd   = $lastNl !== false && $lastNl >= $bodyStart ? $lastNl : $bodyStart;

        if ($bodyEnd > $bodyStart && $s[$bodyEnd - 1] === "\r") {
            --$bodyEnd;
        }

        preg_match('/\A[ \t]*/', substr($s, (int) $lastNl + 1), $indent);

        return [InterpolationKind::Heredoc, $bodyStart, $bodyEnd, $indent[0] ?? ''];
    }

    // ── Simple syntax ────────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function simple(Token $t, int $i, int $bodyEnd, ?DiagnosticBag $bag): array
    {
        $s = $t->lexeme;
        if (preg_match('/\G\$' . self::LABEL . '/', $s, $m, 0, $i) !== 1) {
            return [null, $i];
        }

        $j      = $i + \strlen($m[0]);
        $tokens = [$this->token($t, TokenKind::Variable, $i, $j)];

        if ($j < $bodyEnd && $s[$j] === '[') {
            $offset = $this->varOffset($t, $j, $bodyEnd);

            if ($offset !== null) {
                [$more, $j] = $offset;
                $tokens     = [...$tokens, ...$more];
            }
        } elseif (preg_match('/\G(\?->|->)(' . self::LABEL . ')/', $s, $p, 0, $j) === 1 && $j + \strlen($p[0]) <= $bodyEnd) {
            $arrow    = $p[1] === '->' ? TokenKind::Arrow : TokenKind::NullsafeArrow;
            $tokens[] = $this->token($t, $arrow, $j, $j + \strlen($p[1]));
            $tokens[] = $this->token($t, TokenKind::Identifier, $j + \strlen($p[1]), $j + \strlen($p[0]));
            $j       += \strlen($p[0]);
        }

        return [$this->expressions->parse(TokenCursor::fromTokens($tokens, $bag)), $j];
    }

    /** @return array{list<Token>, int}|null */
    private function varOffset(Token $t, int $open, int $bodyEnd): ?array
    {
        $s = $t->lexeme;
        $k = $open + 1;

        if (preg_match('/\G(?:-?(?:0|[1-9][0-9]*)|0[xX][0-9a-fA-F]+|0[bB][01]+)(?=\])/', $s, $m, 0, $k) === 1) {
            $inner = $this->token($t, TokenKind::LiteralInteger, $k, $k + \strlen($m[0]));
        } elseif (preg_match('/\G' . self::LABEL . '(?=\])/', $s, $m, 0, $k) === 1) {
            // "$a[key]" reads the string key 'key'
            $inner = new Token(TokenKind::LiteralString, "'{$m[0]}'", $this->span($t, $k, $k + \strlen($m[0])));
        } elseif (preg_match('/\G\$' . self::LABEL . '(?=\])/', $s, $m, 0, $k) === 1) {
            $inner = $this->token($t, TokenKind::Variable, $k, $k + \strlen($m[0]));
        } else {
            return null; // not an offset: "[" stays literal text
        }

        $close = $k + \strlen($m[0]);

        if ($close >= $bodyEnd) {
            return null;
        }

        return [[$this->token($t, TokenKind::LeftBracket, $open, $open + 1), $inner, $this->token($t, TokenKind::RightBracket, $close, $close + 1)], $close + 1];
    }

    // ── {$expr} and ${…} ─────────────────────────────────────────────────

    /** @return array{?Node, int} */
    private function braced(Token $t, int $opener, int $from, ?DiagnosticBag $bag, bool $dollarBrace): array
    {
        $tokens = [];
        $depth  = 0;
        $close  = null;

        foreach ((new PhpLexer())->fragment($t->lexeme, $from, $bag) as $tok) {
            if ($tok->kind === TokenKind::Eof) {
                break;
            }

            if ($tok->kind === TokenKind::LeftBrace) {
                ++$depth;
            } elseif ($tok->kind === TokenKind::RightBrace && $depth-- === 0) {
                $close = $tok;

                break;
            }

            $tokens[] = $this->shift($t, $tok);
        }

        if ($close === null || $tokens === []) {
            $bag?->error(DiagnosticCode::UNEXPECTED_TOKEN, PassKind::Parse, 'Unterminated or empty interpolation', $this->span($t, $opener, $from));

            return [null, $opener];
        }

        $end  = $close->span->end->offset;
        $expr = $dollarBrace ? $this->dollarBrace($tokens, $bag) : $this->expression($tokens, $bag);

        return [$expr, $end];
    }

    /** @param non-empty-list<Token> $tokens */
    private function dollarBrace(array $tokens, ?DiagnosticBag $bag): Node
    {
        $first = $tokens[0];
        $isName = preg_match('/\A' . self::LABEL . '\z/', $first->lexeme) === 1 && $first->kind !== TokenKind::Variable;

        // ${name}  →  $name        ${name[expr]}  →  $name[expr]
        if ($isName && (\count($tokens) === 1 || $tokens[1]->kind === TokenKind::LeftBracket)) {
            $variable = new VariableNode('$' . $first->lexeme, $first->span);

            if (\count($tokens) === 1) {
                return $variable;
            }

            $index = $this->expression(\array_slice($tokens, 2, -1), $bag);

            $last = $tokens[array_key_last($tokens)];

            return new ArrayAccessNode($variable, $index, Span::merge($first->span, $last->span));
        }

        // ${expr}  →  variable variable
        $inner = $this->expression($tokens, $bag);

        return (new VariableNode('${…}', $inner->span()))->withAttribute('nameExpression', $inner);
    }

    /** @param list<Token> $tokens */
    private function expression(array $tokens, ?DiagnosticBag $bag): Node
    {
        $cursor = TokenCursor::fromTokens($tokens, $bag);
        $node   = $this->expressions->parse($cursor);

        if (!$cursor->isAtEnd()) {
            $extra = $cursor->current();
            $bag?->error(DiagnosticCode::UNEXPECTED_TOKEN, PassKind::Parse, "Unexpected '{$extra->lexeme}' in interpolation", $extra->span);
        }

        return $node;
    }

    // ── Literal parts ────────────────────────────────────────────────────

    /**
     * A literal reduced to "" (e.g. heredoc indentation before `{$x}`) is
     * not a part — same as the Zend scanner, which emits no empty string.
     *
     * @param list<Node> $parts
     *
     * @return list<Node>
     */
    private static function append(array $parts, LiteralNode $literal): array
    {
        if ($literal->value() !== '') {
            $parts[] = $literal;
        }

        return $parts;
    }

    private function literal(Token $t, int $from, int $to, InterpolationKind $kind, string $indent, int $bodyStart): LiteralNode
    {
        $raw = substr($t->lexeme, $from, $to - $from);

        // Flexible heredoc (PHP 7.3): drop the closing marker's indentation
        // at the start of every body line.
        if ($indent !== '') {
            $n   = \strlen($indent);
            $raw = (string) preg_replace('/(?<=\n)[ \t]{0,' . $n . '}/', '', $raw);

            if ($from === $bodyStart || $t->lexeme[$from - 1] === "\n") {
                $raw = (string) preg_replace('/\A[ \t]{0,' . $n . '}/', '', $raw);
            }
        }

        return new LiteralNode(TokenKind::EncapsedStringPart, self::decode($raw, $kind), $this->span($t, $from, $to));
    }

    private static function decode(string $raw, InterpolationKind $kind): string
    {
        $quote = match ($kind) {
            InterpolationKind::DoubleQuoted => '"',
            InterpolationKind::ShellExec    => '`',
            InterpolationKind::Heredoc      => '',
        };

        return (string) preg_replace_callback(
            '/\\\\(?:([nrtvef\\\\$"`])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            static function (array $m) use ($quote): string {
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
            $raw,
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
        return new Token($kind, substr($t->lexeme, $from, $to - $from), $this->span($t, $from, $to));
    }

    private function shift(Token $t, Token $relative): Token
    {
        return new Token($relative->kind, $relative->lexeme, $this->span($t, $relative->span->start->offset, $relative->span->end->offset));
    }

    private function span(Token $t, int $from, int $to): Span
    {
        return new Span($this->position($t, $from), $this->position($t, $to));
    }

    private function position(Token $t, int $rel): Position
    {
        $before = substr($t->lexeme, 0, $rel);
        $lines  = substr_count($before, "\n");
        $start  = $t->span->start;

        if ($lines === 0) {
            return new Position($start->line, $start->column + $rel, $start->offset + $rel);
        }

        return new Position($start->line + $lines, $rel - (int) strrpos($before, "\n") - 1, $start->offset + $rel);
    }

    private static function isLabelStart(string $c): bool
    {
        return $c !== '' && ($c === '_' || ctype_alpha($c) || $c >= "\x80");
    }
}
