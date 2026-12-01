<?php

declare(strict_types=1);

require_once __DIR__ . '/native-lexer-projection.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\KeywordMap;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Research-only selection by local lexical invariants, not an offline
 * hash allowlist. No tokens escape before the entire native projection
 * succeeds. Unsupported input always takes the original lexer.
 * No support for a resource-budgeted call; caller must preserve that path.
 */
final class GuardedNativeProjection
{
    private const LIMIT = 1_048_576;
    private const NAME = '[a-zA-Z_\x80-\xff\\\\][a-zA-Z0-9_\x80-\xff\\\\]*';
    private const NUMBER = '(?:0[xX][0-9a-fA-F_]*|0[oO][0-7_]*|0[bB][01_]*|(?:[0-9][0-9_]*(?:\.[0-9_]*)?|\.[0-9][0-9_]*)(?:[eE][+-]?[0-9_]*)?)';
    private const CASTS = [
        'int' => TokenKind::CastInt, 'integer' => TokenKind::CastInt,
        'float' => TokenKind::CastFloat, 'double' => TokenKind::CastFloat,
        'string' => TokenKind::CastString, 'binary' => TokenKind::CastString,
        'bool' => TokenKind::CastBool, 'boolean' => TokenKind::CastBool,
        'array' => TokenKind::CastArray, 'object' => TokenKind::CastObject,
        'unset' => TokenKind::CastUnset, 'void' => TokenKind::CastVoid,
    ];

    /** @return array{list<Token>|null,string|null} */
    public static function project(string $source): array
    {
        $size = strlen($source);
        if ($size > self::LIMIT || strtolower(substr($source, 0, 5)) !== '<?php'
            || !in_array($source[5] ?? '', ['', ' ', "\t", "\r", "\n"], true)) {
            return [null, 'source-envelope'];
        }
        try {
            $native = PhpToken::tokenize($source);
        } catch (ParseError) {
            return [null, 'native-parse-error'];
        }
        $count = count($native);
        $tokens = [];
        $offset = 0;
        $line = 1;
        $column = 0;
        for ($i = 0; $i < $count; ++$i) {
            $raw = $native[$i];
            if ($raw->pos !== $offset || $raw->text === '') {
                return [null, 'native-offset'];
            }
            [$pieces, $reason] = self::pieces($source, $native, $i);
            if ($pieces === null) {
                return [null, $reason];
            }
            foreach ($pieces as [$kind, $text]) {
                [$nextLine, $nextColumn] = advanceCoordinates($text, $line, $column);
                $end = $offset + strlen($text);
                if ($kind !== null) {
                    $tokens[] = new Token($kind, $text, new Span(
                        new Position($line, $column, $offset), new Position($nextLine, $nextColumn, $end),
                    ));
                }
                $offset = $end;
                $line = $nextLine;
                $column = $nextColumn;
            }
            if ($offset !== $native[$i]->pos + strlen($native[$i]->text)) {
                return [null, 'native-boundary'];
            }
        }
        if ($offset !== $size) {
            return [null, 'incomplete-source'];
        }
        $tokens[] = new Token(TokenKind::Eof, '', new Span(
            new Position($line, $column, $offset), new Position($line, $column, $offset),
        ));

        return [$tokens, null];
    }

    /** @return array{list<array{?TokenKind,string}>|null,string|null} */
    private static function pieces(string $source, array $native, int &$i): array
    {
        $raw = $native[$i];
        $text = $raw->text;
        $start = $raw->pos;
        $first = $text[0];

        if ($raw->id === T_OPEN_TAG && $start === 0) {
            $trivia = substr($text, 5);
            return preg_match('~^[ \t\r\n]*$~D', $trivia) === 1
                ? [[[TokenKind::OpenTag, substr($text, 0, 5)], [null, $trivia]], null]
                : [null, 'open-tag-trivia'];
        }
        if ($raw->id === T_WHITESPACE) {
            return preg_match('~^[ \t\r\n]+$~D', $text) === 1 ? [[[null, $text]], null] : [null, 'whitespace'];
        }
        if ($raw->id === T_COMMENT || $raw->id === T_DOC_COMMENT) {
            return self::comment($source, $raw) ? [[[null, $text]], null] : [null, 'comment-boundary'];
        }
        if (in_array($raw->id, [T_INLINE_HTML, T_CLOSE_TAG, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_YIELD_FROM, T_HALT_COMPILER], true)) {
            return [null, 'unsupported-' . token_name($raw->id)];
        }
        // The custom scanner treats binary prefixes as a name and a string.
        if (($first === 'b' || $first === 'B') && isset($text[1]) && ($text[1] === "'" || $text[1] === '"')) {
            $literal = self::literal($source, $start + 1, $text[1]);
            if ($literal !== null && $first . $literal === $text) {
                return [[[TokenKind::Identifier, $first], [TokenKind::LiteralString, $literal]], null];
            }
            return [null, 'binary-string-boundary'];
        }
        if ($first === "'" || $first === '"' || $first === chr(96)) {
            $literal = self::literal($source, $start, $first);
            if ($literal === null || !self::align($native, $i, $start + strlen($literal))) {
                return [null, 'string-boundary'];
            }
            return [[[$first === chr(96) ? TokenKind::LiteralEncapsedString : TokenKind::LiteralString, $literal]], null];
        }
        if ($first === '(' && preg_match('~\G\([ \t]*([a-zA-Z]+)[ \t]*\)~', $source, $m, 0, $start) === 1) {
            $kind = self::CASTS[strtolower($m[1])] ?? null;
            if ($kind !== null) {
                if (!self::align($native, $i, $start + strlen($m[0]))) {
                    return [null, 'cast-boundary'];
                }
                return [[[$kind, $m[0]]], null];
            }
        }
        if ($first === '$') {
            if (preg_match('~\G\$[a-zA-Z0-9_\x80-\xff]*~', $source, $m, 0, $start) !== 1 || $m[0] !== $text) {
                return [null, 'variable-boundary'];
            }
            return [[[TokenKind::Variable, $text]], null];
        }
        if (preg_match('~\G' . self::NUMBER . '~', $source, $m, 0, $start) === 1) {
            if ($m[0] !== $text) {
                return [null, 'numeric-boundary'];
            }
            $radix = preg_match('~^0[xXoObB]~', $text) === 1;
            $kind = !$radix && strpbrk($text, '.eE') !== false ? TokenKind::LiteralFloat : TokenKind::LiteralInteger;
            return [[[$kind, $text]], null];
        }
        if (preg_match('~\G' . self::NAME . '~', $source, $m, 0, $start) === 1) {
            $name = $m[0];
            $lower = strtolower($name);
            if ($lower === 'yield' || $lower === '__halt_compiler') {
                return [null, 'contextual-name'];
            }
            $set = match ($lower) {
                'private' => TokenKind::KwPrivateSet, 'protected' => TokenKind::KwProtectedSet,
                'public' => TokenKind::KwPublicSet, default => null,
            };
            if ($set !== null && substr($source, $start + strlen($name), 5) === '(set)') {
                if (!self::align($native, $i, $start + strlen($name) + 5)) {
                    return [null, 'visibility-boundary'];
                }
                return [[[$set, $name . '(set)']], null];
            }
            if ($name !== $text) {
                return [null, 'name-boundary'];
            }
            $kind = KeywordMap::lookup($name) ?? (str_contains($name, '\\')
                ? (str_starts_with($name, '\\') ? TokenKind::FullyQualifiedName : TokenKind::QualifiedName)
                : TokenKind::Identifier);
            return [[[$kind, $name]], null];
        }
        // Heredoc needs its own tolerant scanner; never reinterpret its opener.
        if (substr($source, $start, 3) === '<<<' || substr($source, $start, 2) === '?>') {
            return [null, 'heredoc-or-close-tag'];
        }
        for ($length = 3; $length >= 1; --$length) {
            $operator = substr($source, $start, $length);
            $kind = strlen($operator) === $length ? (NATIVE_OPERATORS[$operator] ?? null) : null;
            if ($kind !== null) {
                if (!self::align($native, $i, $start + $length)) {
                    return [null, 'operator-boundary'];
                }
                return [[[$kind, $operator]], null];
            }
        }

        return [null, 'unsupported-' . token_name($raw->id)];
    }

    private static function literal(string $source, int $offset, string $quote): ?string
    {
        $q = preg_quote($quote, '~');
        $pattern = '~\G' . $q . '(?:[^' . $q . '\\\\]++|\\\\[\s\S])*+' . $q . '~';
        return preg_match($pattern, $source, $m, 0, $offset) === 1 ? $m[0] : null;
    }

    /** Accept only complete, contiguous native pieces; never split a piece. */
    private static function align(array $native, int &$i, int $end): bool
    {
        $last = $native[$i]->pos + strlen($native[$i]->text);
        while ($last < $end) {
            if (!isset($native[$i + 1]) || $native[$i + 1]->pos !== $last) {
                return false;
            }
            ++$i;
            $last += strlen($native[$i]->text);
        }

        return $last === $end;
    }

    private static function comment(string $source, PhpToken $raw): bool
    {
        if (str_starts_with($raw->text, '#[')) {
            return false; // Zend can classify an attribute opener as trivia in recovery states.
        }
        if (str_starts_with($raw->text, '/*')) {
            $end = strpos($source, '*/', $raw->pos + 2);
            return $end !== false && $end + 2 === $raw->pos + strlen($raw->text);
        }
        if (!str_starts_with($raw->text, '//') && !str_starts_with($raw->text, '#')) {
            return false;
        }
        $end = $raw->pos + strlen($raw->text);
        $lf = strpos($source, "\n", $raw->pos);
        $close = strpos($source, '?>', $raw->pos);
        return $end === min($lf === false ? strlen($source) : $lf, $close === false ? strlen($source) : $close);
    }
}

/** @return Generator<int,Token> */
function guardedTokens(string $source, ?DiagnosticBag $bag = null): Generator
{
    [$tokens, $reason] = GuardedNativeProjection::project($source);
    if ($tokens !== null) {
        yield from $tokens;
        return;
    }
    yield from (new PhpLexer())->tokens($source, $bag);
}
