<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Lexer;

use KaririCode\Parser\Enum\TokenKind;

// ── Native token projection ──────────────────────────────────────────
//
// The engine's own scanner (ext/tokenizer, PhpToken::tokenize) recognises
// a source an order of magnitude faster than PhpLexer's byte loop. This
// class maps its tokens onto the exact stream PhpLexer would yield: same
// kinds, lexemes and positions. Wherever the two scanners can disagree
// (spellings PhpLexer joins and Zend splits, host-version differences,
// lexical errors), the projection declines and the caller lexes with
// PhpLexer, so the parser's output never depends on the path taken.

/**
 * Lexes a whole source with PhpToken::tokenize and projects the result onto
 * PhpLexer's token stream, Eof last; null when the projection cannot
 * guarantee the identical stream or when PhpLexer would report a lexical
 * diagnostic.
 *
 * Preconditions: unbudgeted lexing only; the caller keeps PhpLexer for every
 * declined source. Positions count lines by "\n" and columns in bytes, as
 * PhpLexer does.
 *
 * Thread-safety: an operator table and a bounded spelling cache per
 * instance; no per-parse state.
 *
 * Side effects: none (the native tokenizer reports nothing without
 * TOKEN_PARSE).
 *
 * Example:
 *
 *     $columns = (new NativeTokenStream())->columns($source);
 *     $cursor  = $columns === null ? $fallback() : TokenCursor::fromColumns($columns, $bag);
 *
 * References: ADR-005 (lexer hot path); PERF-A (native lexical
 * classification). ARFA 1.3 P2: same token contract, eager only on the
 * bounded indexed path.
 *
 * @internal
 */
final class NativeTokenStream
{
    private const array QUOTES = ["'" => TokenKind::LiteralString, '"' => TokenKind::LiteralString];

    private const string NAME_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    private const string HEREDOC_OPENER = '/\G<<<[ \t]*(["\']?)([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\1\r?\n/';

    // Explicit ASCII case pairs keep the preflight independent of LC_CTYPE.
    // In particular, PCRE's caseless I/i comparison differs in Turkish locales.
    private const string SPLIT_CAST_SPELLING = '/\([ \t]*(?:[iI][nN][tT](?:[eE][gG][eE][rR])?|[fF][lL][oO][aA][tT]|[dD][oO][uU][bB][lL][eE]|[sS][tT][rR][iI][nN][gG]|[bB][iI][nN][aA][rR][yY]|[bB][oO][oO][lL](?:[eE][aA][nN])?|[aA][rR][rR][aA][yY]|[oO][bB][jJ][eE][cC][tT]|[uU][nN][sS][eE][tT]|[vV][oO][iI][dD])[ \t]*\)/';

    private const int KEYWORD_CACHE_LIMIT = 4096;

    /**
     * Kinds PhpLexer's name scan yields: a `\` right after one continues the name.
     *
     * @var array<string, true>
     */
    private const array NAME_RUN = [
        'Identifier' => true, 'QualifiedName' => true, 'FullyQualifiedName' => true, 'RelativeName' => true,
        'KwAbstract' => true, 'KwAnd' => true, 'KwArray' => true, 'KwAs' => true, 'KwBreak' => true,
        'KwCallable' => true, 'KwCase' => true, 'KwCatch' => true, 'KwClass' => true, 'KwClone' => true,
        'KwConst' => true, 'KwContinue' => true, 'KwDeclare' => true, 'KwDefault' => true, 'KwDo' => true,
        'KwEcho' => true, 'KwElse' => true, 'KwElseif' => true, 'KwEmpty' => true, 'KwEndDeclare' => true,
        'KwEndFor' => true, 'KwEndForeach' => true, 'KwEndIf' => true, 'KwEndSwitch' => true,
        'KwEndWhile' => true, 'KwEnum' => true, 'KwEval' => true, 'KwExit' => true, 'KwExtends' => true,
        'KwFinal' => true, 'KwFinally' => true, 'KwFn' => true, 'KwFor' => true, 'KwForeach' => true,
        'KwFunction' => true, 'KwGlobal' => true, 'KwGoto' => true, 'KwIf' => true, 'KwImplements' => true,
        'KwInclude' => true, 'KwIncludeOnce' => true, 'KwInstanceof' => true, 'KwInsteadof' => true,
        'KwInterface' => true, 'KwIsset' => true, 'KwList' => true, 'KwMatch' => true, 'KwNamespace' => true,
        'KwNew' => true, 'KwOr' => true, 'KwPrint' => true, 'KwPrivate' => true, 'KwProtected' => true,
        'KwPublic' => true, 'KwReadonly' => true, 'KwRequire' => true, 'KwRequireOnce' => true,
        'KwReturn' => true, 'KwStatic' => true, 'KwSwitch' => true, 'KwThrow' => true, 'KwTrait' => true,
        'KwTry' => true, 'KwUnset' => true, 'KwUse' => true, 'KwVar' => true, 'KwWhile' => true,
        'KwXor' => true, 'KwYield' => true, 'KwBool' => true, 'KwInt' => true, 'KwFloat' => true,
        'KwString' => true, 'KwVoid' => true, 'KwNever' => true, 'KwNull' => true, 'KwTrue' => true,
        'KwFalse' => true, 'KwMixed' => true, 'KwIterable' => true, 'KwObject' => true, 'KwSelf' => true,
        'KwParent' => true, 'MagicClass' => true, 'MagicDir' => true, 'MagicFile' => true,
        'MagicFunction' => true, 'MagicLine' => true, 'MagicMethod' => true, 'MagicNamespace' => true,
        'MagicTrait' => true, 'MagicProperty' => true,
    ];

    /**
     * Keywords PhpLexer may join with what follows: `yield from`, `private(set)`.
     *
     * @var array<string, true>
     */
    private const array JOINING = ['KwYield' => true, 'KwPrivate' => true, 'KwProtected' => true, 'KwPublic' => true];

    /** Cast spellings PhpLexer recognises, as scanCast() maps them. */
    private const array CASTS = [
        'int'     => TokenKind::CastInt,
        'integer' => TokenKind::CastInt,
        'float'   => TokenKind::CastFloat,
        'double'  => TokenKind::CastFloat,
        'string'  => TokenKind::CastString,
        'binary'  => TokenKind::CastString,
        'bool'    => TokenKind::CastBool,
        'boolean' => TokenKind::CastBool,
        'array'   => TokenKind::CastArray,
        'object'  => TokenKind::CastObject,
        'unset'   => TokenKind::CastUnset,
        'void'    => TokenKind::CastVoid,
    ];

    /**
     * Operators, punctuation, keywords and variables by native id, null for
     * the other ids: a packed list, which the tracing JIT reads inline
     * (ADR-022).
     *
     * @var list<TokenKind|null>
     */
    private readonly array $table;

    /** @var list<TokenKind|null> */
    private readonly array $plainParenTable;

    /** @var list<TokenKind|null> */
    private readonly array $plainStringTable;

    /** @var list<TokenKind|null> */
    private readonly array $plainTable;

    /** @var array<int, list<array{int, string, int, int}>> */
    private array $found = [];

    private int $commentLine = 0;

    private int $commentLineStart = 0;

    private ?\PhpToken $haltData = null;

    /** @var array<string, TokenKind> T_STRING spelling => kind, bounded */
    private array $identifiers = [];

    private readonly bool $available;

    public function __construct()
    {
        $this->available = \class_exists(\PhpToken::class, false);
        $this->table     = $this->available
            ? self::packed(self::operatorKinds() + self::keywordKinds() + [\T_VARIABLE => TokenKind::Variable, \T_LNUMBER => TokenKind::LiteralInteger, \T_NAME_QUALIFIED => TokenKind::QualifiedName])
            : [];
        $this->plainParenTable = $this->available ? \array_values(\array_replace($this->table, [40 => TokenKind::LeftParen])) : [];
        $this->plainStringTable = $this->available ? \array_values(\array_replace($this->table, [\T_CONSTANT_ENCAPSED_STRING => TokenKind::LiteralString])) : [];
        $this->plainTable = $this->available ? \array_values(\array_replace($this->plainParenTable, [\T_CONSTANT_ENCAPSED_STRING => TokenKind::LiteralString])) : [];
    }

    /**
     * @param non-empty-array<int, TokenKind> $kinds
     * @return list<TokenKind|null>
     */
    private static function packed(array $kinds): array
    {
        $table = [];

        for ($id = 0, $last = \max(\array_keys($kinds)); $id <= $last; ++$id) {
            $table[] = $kinds[$id] ?? null;
        }

        return $table;
    }

    /**
     * The projected stream as columns — kinds, lexemes and start offsets,
     * Eof last, then the source — for TokenCursor::fromColumns(): lines and
     * columns follow from the offsets (ADR-020).
     * When $comments is given, the source's comments are loaded into it, the
     * entries PhpLexer would record; a declined source loads none.
     *
     * @return array{list<TokenKind>, list<string>, list<int>, string}|null
     */
    public function columns(string $source, ?CommentBuffer $comments = null): ?array
    {
        if (!$this->available) {
            return null;
        }

        // PhpLexer counts lines and ends comments at "\n" only. An octal
        // escape above \377 makes the engine raise a compile warning while
        // it scans; PhpLexer raises nothing, so the projection declines.
        if ((\str_contains($source, "\r") && \preg_match('/\r(?!\n)/', $source) === 1)
            || (\str_contains($source, '\\') && \preg_match('/\\\\[4-7][0-7]{2}/', $source) === 1)) {
            return null;
        }

        /** @phpstan-var list<\PhpToken> $native the engine builds a packed list, which PhpToken::tokenize()'s stub declares as an array (E-077) */
        $native = \PhpToken::tokenize($source);

        $projection = $this->project($source, $native, $comments);
        // A long-lived lexer must not retain comments or halt payloads from
        // the previous source after the result has been handed to its caller.
        $this->found = [];
        $this->haltData = null;

        return $projection;
    }

    /** @return list<TokenKind|null> */
    private function tableForSource(string $source): array
    {
        // A split cast can change the projection only if its complete spelling
        // occurs in the source. An inconclusive scan retains the general path.
        // Zend's constant string token starts with a quote unless it has a
        // binary prefix; the lexer declines those, so retain its quote check
        // whenever the source contains any such prefix. These conservative
        // scans may select the general table for text inside comments/strings.
        $plainParen = \preg_match(self::SPLIT_CAST_SPELLING, $source) === 0;
        $plainString = !\str_contains($source, "b'") && !\str_contains($source, 'b"')
            && !\str_contains($source, "B'") && !\str_contains($source, 'B"');

        if ($plainParen) {
            return $plainString ? $this->plainTable : $this->plainParenTable;
        }

        return $plainString ? $this->plainStringTable : $this->table;
    }

    /**
     * The hot loop: whitespace, operators, keywords, variables and
     * identifiers inline; every other native token through special().
     * Appends one row per token to the columns; no objects are built.
     * Comments keep the engine's line numbers, which are PhpLexer's once
     * bare "\r" is excluded.
     *
     * @param list<\PhpToken> $native
     * @return array{list<TokenKind>, list<string>, list<int>, string}|null
     */
    private function project(string $source, array $native, ?CommentBuffer $comments): ?array
    {
        $table                  = $this->tableForSource($source);
        $leftParen              = TokenKind::LeftParen;
        $kinds                  = [];
        $lexemes                = [];
        $offsets                = [];
        $this->found            = [];
        $this->haltData         = null;
        $this->commentLine      = 0;
        $this->commentLineStart = 0;

        foreach ($native as $i => $t) {
            $id = $t->id;
            if ($id === \T_WHITESPACE) {
                continue;
            } elseif (isset($table[$id])) {
                $kinds[]   = $table[$id];
                $lexemes[] = $t->text;
                $offsets[] = $t->pos;

                continue;
            } elseif ($id === \T_STRING) {
                $text = $t->text;
                $kind = $this->identifiers[$text] ?? $this->identifier($text, $source, $native, $i);
            } elseif ($id === 40 && !self::mayCast($native, $i)) {
                $kind = $leftParen;
                $text = '(';
            } elseif ($id === \T_CONSTANT_ENCAPSED_STRING) {
                $text = $t->text;
                $kind = self::QUOTES[$text[0]] ?? null;
            } else {
                $piece = $this->piece($source, $native, $i, \count($kinds));
                if ($piece === false) {
                    continue;
                } elseif (self::joinsPrevious($piece, $kinds, $lexemes, $offsets)) {
                    $text = (\array_pop($lexemes) ?? throw new \LogicException('Missing name prefix')) . $t->text;
                    \array_pop($kinds);
                    $kinds[]   = self::nameKind($text);
                    $lexemes[] = $text;

                    continue;
                }

                [$kind, $text] = $piece ?? [null, ''];
            }

            if ($kind === null) {
                return null;
            }
            $kinds[]   = $kind;
            $lexemes[] = $text;
            $offsets[] = $t->pos;
        }

        self::appendHaltData($this->haltData, $kinds, $lexemes, $offsets);
        $kinds[]   = TokenKind::Eof;
        $lexemes[] = '';
        $offsets[] = \strlen($source);
        $comments?->load($this->found);

        return [$kinds, $lexemes, $offsets, $source];
    }

    /**
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|false|null False for a collected comment, null to decline.
     */
    private function piece(string $source, array $native, int $i, int $index): array|false|null
    {
        $t = $native[$i];
        if ($t->id === \T_COMMENT || $t->id === \T_DOC_COMMENT) {
            return $this->collectComment($source, $t, $index) ? false : null;
        }

        if ($t->id === \T_NAME_FULLY_QUALIFIED) {
            return [TokenKind::FullyQualifiedName, $t->text, $t->pos];
        }

        return $this->multiToken($source, $native, $i);
    }

    /**
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private function multiToken(string $source, array $native, int $i): ?array
    {
        $t     = $native[$i];
        $piece = self::special($source, $native, $i);
        if ($t->id === \T_HALT_COMPILER) {
            $this->haltData = self::takeHaltData($native, $i);
        }
        if ($piece === null) {
            return null;
        }
        if ($piece[2] > $i) {
            self::skip($native, $i, $piece[2]);
        }

        $piece[2] = $t->pos;

        return $piece;
    }

    private function collectComment(string $source, \PhpToken $t, int $index): bool
    {
        $text = $t->text;
        if ($text[0] === '#' ? (\strlen($text) > 1 && $text[1] === '[') : $text[1] === '*' && (\strlen($text) < 4 || !\str_ends_with($text, '*/'))) {
            return false;
        }

        $line = $t->line;
        $pos = $t->pos;
        if ($line !== $this->commentLine) {
            $this->commentLine      = $line;
            $this->commentLineStart = self::lineStart($source, $pos);
        }
        $this->found[$index][] = [$pos, $text, $line, $pos - $this->commentLineStart];

        return true;
    }

    /**
     * @param array{TokenKind, string, int}|null $piece
     * @param list<TokenKind> $kinds
     * @param list<string> $lexemes
     * @param list<int> $offsets
     */
    private static function joinsPrevious(?array $piece, array $kinds, array $lexemes, array $offsets): bool
    {
        if ($piece === null || ($piece[0] !== TokenKind::QualifiedName && $piece[0] !== TokenKind::FullyQualifiedName)) {
            return false;
        }
        $previous = \count($kinds) - 1;

        return $previous >= 0 && $offsets[$previous] + \strlen($lexemes[$previous]) === $piece[2] && isset(self::NAME_RUN[$kinds[$previous]->name]);
    }

    /**
     * @param list<TokenKind> $kinds
     * @param list<string> $lexemes
     * @param list<int> $offsets
     */
    private static function appendHaltData(?\PhpToken $haltData, array &$kinds, array &$lexemes, array &$offsets): void
    {
        if ($haltData !== null) {
            // What follows `__halt_compiler()`: PhpLexer's one InlineHtml,
            // open tags and all, on the line PhpLexer counts (after a close
            // tag, the tokenizer keeps the tag's line).
            $kinds[]   = TokenKind::InlineHtml;
            $lexemes[] = $haltData->text;
            $offsets[] = $haltData->pos;
        }
    }

    /**
     * The native tokens after $i up to $last, which one piece spans, become
     * trivia the loop skips. Out of the loop: an inner loop there ends the
     * JIT's trace of it (ADR-022). Reading each element into a local before
     * mutating its id keeps Zend on FETCH_DIM_R instead of FETCH_DIM_W, so
     * the shared by-value $native array is not copy-on-write separated on
     * every multi-token piece (O(N^2) up to MAX_INDEXED_SOURCE_BYTES).
     *
     * @param list<\PhpToken> $native
     */
    private static function skip(array $native, int $i, int $last): void
    {
        for ($k = $i; $k < $last;) {
            $token     = $native[++$k];
            $token->id = \T_WHITESPACE;
        }
    }

    /** Byte offset of the line containing $pos in $source (out of project()'s loop). */
    private static function lineStart(string $source, int $pos): int
    {
        $newline = \strrpos(haystack: $source, needle: "\n", offset: $pos - \strlen($source));

        return $newline === false ? 0 : $newline + 1;
    }

    /**
     * The kind of the T_STRING spelling at native index $i, cached unless it
     * is JOINING; null when PhpLexer joins it with what follows.
     *
     * @param list<\PhpToken> $native
     */
    private function identifier(string $text, string $source, array $native, int $i): ?TokenKind
    {
        if (\count($this->identifiers) >= self::KEYWORD_CACHE_LIMIT) {
            $this->identifiers = [];
        }

        $keyword = KeywordMap::lookup($text);

        if ($keyword === null) {
            return $this->identifiers[$text] = TokenKind::Identifier;
        }

        if (!isset(self::JOINING[$keyword->name])) {
            return $this->identifiers[$text] = $keyword;
        }

        return self::joinsNext($source, $native, $i) ? null : $keyword;
    }

    /**
     * Kind, lexeme and the index of the last native token consumed for the
     * tokens that need a check, a merge or a multi-line lexeme; null when
     * PhpLexer could scan the source differently.
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function special(string $source, array $native, int $i): ?array
    {
        $t    = $native[$i];
        $text = $t->text;

        return match ($t->id) {
            \T_LNUMBER, \T_DNUMBER => self::number($text, $i),
            40 => self::spelledCast($source, $native, $i),
            \T_NAME_RELATIVE, \T_NS_SEPARATOR => self::name($source, $t, $i),
            34, 96 => self::quoted($source, $native, $i),
            \T_START_HEREDOC => self::heredoc($source, $native, $i),
            \T_OPEN_TAG => self::openTag($source, $text, $t->pos, $i),
            \T_CLOSE_TAG => [TokenKind::CloseTag, $text, $i],
            \T_INLINE_HTML => \str_contains($text, '<?') ? null : [TokenKind::InlineHtml, $text, $i],
            \T_HALT_COMPILER => self::haltCompiler($native, $i),
            \T_YIELD => self::joinsNext($source, $native, $i) ? null : [TokenKind::KwYield, $text, $i],
            \T_YIELD_FROM => \preg_match('/\Ayield[ \t\n]+from\z/i', $text) === 1 ? [TokenKind::KwYieldFrom, $text, $i] : null,
            \T_PUBLIC_SET, \T_PROTECTED_SET, \T_PRIVATE_SET => self::asymmetricVisibility($text, $i),
            \T_INT_CAST, \T_DOUBLE_CAST, \T_STRING_CAST, \T_BOOL_CAST, \T_ARRAY_CAST, \T_OBJECT_CAST, \T_UNSET_CAST => self::cast($text, $i),
            36 => self::dollar($source, $t->pos, $i),
            124 => self::pipe($native, $i),
            default => null,
        };
    }

    /**
     * `__halt_compiler`, a name to PhpLexer. After `::` Zend compiles a
     * method call and PhpLexer reads on where the tokenizer stops: decline.
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function haltCompiler(array $native, int $i): ?array
    {
        $before = $i - 1;

        // The first token, an open tag or inline HTML, ends the walk at the latest.
        while (isset($native[$before]) && ($native[$before]->id === \T_WHITESPACE || $native[$before]->id === \T_COMMENT || $native[$before]->id === \T_DOC_COMMENT)) {
            --$before;
        }

        return $native[$before]->id === \T_DOUBLE_COLON ? null : [TokenKind::Identifier, $native[$i]->text, $i];
    }

    /**
     * The T_INLINE_HTML that holds the source after the `__halt_compiler` at
     * $i, null if none does: Zend's tokenizer stops three tokens on,
     * whitespace, open tags and comments left out, and returns the rest as
     * one token, as PhpLexer does. The data is no token of PHP's: it is
     * marked as whitespace, so the projection's loop passes over it, and it
     * takes the last row.
     *
     * @param list<\PhpToken> $native
     */
    private static function takeHaltData(array $native, int $i): ?\PhpToken
    {
        $left = 3;
        $next = $i + 1;

        for (; isset($native[$next]) && $left > 0; ++$next) {
            $id    = $native[$next]->id;
            $left -= $id === \T_WHITESPACE || $id === \T_OPEN_TAG || $id === \T_COMMENT || $id === \T_DOC_COMMENT ? 0 : 1;
        }

        // Past the end of the source when it ends before the third token.
        $data = $native[$next] ?? null;

        if ($data === null || $data->id !== \T_INLINE_HTML) {
            return null;
        }

        $data->id = \T_WHITESPACE;

        return $data;
    }

    /**
     * PhpLexer joins `yield` + trivia + `from`, and `private` + `(set)`,
     * wherever they appear; Zend does not after `->` and `?->`, nor across
     * every kind of trivia.
     *
     * @param list<\PhpToken> $native
     */
    private static function joinsNext(string $source, array $native, int $i): bool
    {
        $t = $native[$i];

        if (\strtolower($t->text) !== 'yield') {
            return \substr(string: $source, offset: $t->pos + \strlen($t->text), length: 5) === '(set)';
        }

        for ($j = $i + 1; isset($native[$j]); ++$j) {
            $id = $native[$j]->id;

            if ($id !== \T_WHITESPACE && $id !== \T_COMMENT && $id !== \T_DOC_COMMENT) {
                return \strtolower($native[$j]->text) === 'from';
            }
        }

        return false;
    }

    /** @return array{TokenKind, string, int}|null */
    private static function asymmetricVisibility(string $text, int $i): ?array
    {
        if (!\str_ends_with($text, '(set)')) {
            return null;
        }

        return match (\strtolower(\substr(string: $text, offset: 0, length: -5))) {
            'private'   => [TokenKind::KwPrivateSet, $text, $i],
            'protected' => [TokenKind::KwProtectedSet, $text, $i],
            default     => [TokenKind::KwPublicSet, $text, $i],
        };
    }

    /** @return array{TokenKind, string, int}|null */
    private static function cast(string $text, int $i): ?array
    {
        $kind = self::CASTS[\strtolower(\trim(\substr(string: $text, offset: 1, length: -1), " \t"))] ?? null;

        return $kind === null ? null : [$kind, $text, $i];
    }

    /**
     * PhpLexer scans `$` then name bytes, digits included: `$1` is one
     * variable there and two Zend tokens.
     *
     * @return array{TokenKind, string, int}|null
     */
    private static function dollar(string $source, int $pos, int $i): ?array
    {
        $next = $source[$pos + 1] ?? '';

        return $next >= '0' && $next <= '9' ? null : [TokenKind::Variable, '$', $i];
    }

    /**
     * Whether the `(` at $i, which a token follows, can open a spelled cast:
     * a cast spelling after it, trivia allowed. `(void)` is one cast token in
     * PhpLexer and, before PHP 8.5, three Zend tokens; spelledCast() decides.
     *
     * @param list<\PhpToken> $native
     */
    private static function mayCast(array $native, int $i): bool
    {
        $next = $native[$i + 1]->id ?? 0;
        if ($next !== \T_STRING && $next !== \T_WHITESPACE) {
            return false;
        }

        $at = $next === \T_WHITESPACE ? $i + 2 : $i + 1;

        return isset($native[$at]) && $native[$at]->id === \T_STRING && isset(self::CASTS[\strtolower($native[$at]->text)]);
    }

    /**
     * `(`, trivia and a cast spelling: one CastVoid where PhpLexer scans
     * `(void)`; a decline where PhpLexer scans another cast Zend split.
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function spelledCast(string $source, array $native, int $i): ?array
    {
        if (\preg_match(pattern: '/\G\([ \t]*([a-zA-Z]+)[ \t]*\)/', subject: $source, matches: $m, flags: 0, offset: $native[$i]->pos) !== 1) {
            return [TokenKind::LeftParen, '(', $i];
        }

        if (\strtolower($m[1]) !== 'void') {
            return null;
        }

        $end = $native[$i]->pos + \strlen($m[0]);
        $j   = $i;

        while (isset($native[$j + 1]) && $native[$j + 1]->pos < $end) {
            ++$j;
        }

        return [TokenKind::CastVoid, $m[0], $j];
    }

    /**
     * `|>` is one token in PhpLexer and, before PHP 8.5, two Zend tokens.
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function pipe(array $native, int $i): ?array
    {
        $next = $native[$i + 1] ?? null;

        if ($next === null || $next->pos !== $native[$i]->pos + 1 || $next->text[0] !== '>') {
            return [TokenKind::Pipe, '|', $i];
        }

        return $next->text === '>' ? [TokenKind::PipeForward, '|>', $i + 1] : null;
    }

    /**
     * A number: PhpLexer scans numbers as Zend's scanner does, so the text
     * is the token's; the kind comes from its shape, as PhpLexer gives it
     * (an integer past PHP_INT_MAX is T_DNUMBER for Zend and still an
     * integer literal).
     *
     * @return array{TokenKind, string, int}
     */
    private static function number(string $text, int $i): array
    {
        $radix = $text[0] === '0' && \strspn($text[1] ?? '', 'xXoObB') === 1;

        return [!$radix && \strpbrk($text, '.eE') !== false ? TokenKind::LiteralFloat : TokenKind::LiteralInteger, $text, $i];
    }

    /**
     * Qualified names and namespace separators. A separator right after a
     * name continues it (PhpLexer scans names and `\` as one run, and the
     * loop merges them); a name byte right after the run would continue it
     * too. Zend ends a name before one only after a lone `\`, as in `A\1`.
     *
     * @return array{TokenKind, string, int}|null
     */
    private static function name(string $source, \PhpToken $t, int $i): ?array
    {
        $text = $t->text;

        return \strspn(string: $source, characters: self::NAME_BYTES, offset: $t->pos + \strlen($text), length: 1) === 1 ? null : [self::nameKind($text), $text, $i];
    }

    private static function nameKind(string $lexeme): TokenKind
    {
        if (!\str_contains($lexeme, '\\')) {
            return KeywordMap::lookup($lexeme) ?? TokenKind::Identifier;
        }

        return \str_starts_with($lexeme, '\\') ? TokenKind::FullyQualifiedName : TokenKind::QualifiedName;
    }

    /**
     * `"…"` and backticks with interpolation: one PhpLexer token up to Zend's
     * own closing quote, which PhpLexer finds the same way (strings, braces
     * and comments nest in an interpolation).
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function quoted(string $source, array $native, int $i): ?array
    {
        $open = $native[$i];

        // A binary prefix (`b"…"`): PhpLexer reads the `b` as a name.
        if (\strlen($open->text) !== 1) {
            return null;
        }

        $k = self::closer($native, $i, $open->id);

        return $k === null ? null : [
            $open->id === 34 ? TokenKind::LiteralString : TokenKind::LiteralEncapsedString,
            \substr(string: $source, offset: $open->pos, length: $native[$k]->pos + 1 - $open->pos),
            $k,
        ];
    }

    /**
     * Index of the native token that closes the string opened at $i: its
     * quote outside every interpolation. Null for a string Zend leaves open,
     * or whose interpolation holds a heredoc or a close tag, which PhpLexer
     * does not follow there.
     *
     * @param list<\PhpToken> $native
     */
    private static function closer(array $native, int $i, int $quote): ?int
    {
        $depth = 0;

        for ($k = $i + 1; isset($native[$k]); ++$k) {
            $id = $native[$k]->id;

            if ($depth === 0 && $id === $quote) {
                return $k;
            }

            if ($id === \T_START_HEREDOC || $id === \T_CLOSE_TAG) {
                return null;
            }

            $depth += match ($id) {
                \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES, 123 => 1,
                125 => -1,
                default => 0,
            };
        }

        return null;
    }

    /**
     * Heredoc and nowdoc: PhpLexer's own opener and closer patterns; the
     * first native T_END_HEREDOC must end where PhpLexer's closer ends.
     *
     * @param list<\PhpToken> $native
     * @return array{TokenKind, string, int}|null
     */
    private static function heredoc(string $source, array $native, int $i): ?array
    {
        $open = $native[$i];

        if (\preg_match(pattern: self::HEREDOC_OPENER, subject: $source, matches: $m, flags: 0, offset: $open->pos) !== 1 || \strlen($m[0]) !== \strlen($open->text)) {
            return null;
        }

        // A label holds no pattern syntax: letters, digits, `_` and bytes from \x80.
        $closer = '/^[ \t]*' . $m[2] . '(?![a-zA-Z0-9_\x80-\xff])/m';

        if (\preg_match(pattern: $closer, subject: $source, matches: $close, flags: PREG_OFFSET_CAPTURE, offset: $open->pos + \strlen($open->text)) !== 1) {
            return null;
        }

        $end = $close[0][1] + \strlen($close[0][0]);

        for ($k = $i + 1; isset($native[$k]); ++$k) {
            $t = $native[$k];

            if ($t->id === \T_START_HEREDOC) {
                return null;
            }

            if ($t->id === \T_END_HEREDOC) {
                return $t->pos + \strlen($t->text) === $end
                    ? [$m[1] === "'" ? TokenKind::LiteralString : TokenKind::LiteralEncapsedString, \substr(string: $source, offset: $open->pos, length: $end - $open->pos), $k]
                    : null;
            }
        }

        return null;
    }

    /** @return array{TokenKind, string, int}|null */
    private static function openTag(string $source, string $text, int $pos, int $i): ?array
    {
        if (\strtolower(\substr(string: $text, offset: 0, length: 5)) === '<?php') {
            return [TokenKind::OpenTag, \substr(string: $text, offset: 0, length: 5), $i];
        }

        // A short tag where PhpLexer reads `<?php` (no whitespace after it).
        if ($text !== '<?' || \strtolower(\substr(string: $source, offset: $pos, length: 5)) === '<?php') {
            return null;
        }

        return [TokenKind::OpenTagShort, '<?', $i];
    }

    /** @return array<int, TokenKind> */
    private static function operatorKinds(): array
    {
        $kinds = [
            59 => TokenKind::Semicolon, 44 => TokenKind::Comma, 46 => TokenKind::Concat,
            91 => TokenKind::LeftBracket, 93 => TokenKind::RightBracket, 123 => TokenKind::LeftBrace,
            125 => TokenKind::RightBrace, 41 => TokenKind::RightParen, 58 => TokenKind::Colon,
            63 => TokenKind::Question, 33 => TokenKind::BoolNot, 126 => TokenKind::Tilde,
            64 => TokenKind::At, 61 => TokenKind::Assign, 60 => TokenKind::Less,
            62 => TokenKind::Greater, 43 => TokenKind::Plus, 45 => TokenKind::Minus,
            42 => TokenKind::Asterisk, 47 => TokenKind::Slash, 37 => TokenKind::Percent,
            94 => TokenKind::Caret, \T_SL => TokenKind::ShiftLeft,
            \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG => TokenKind::Ampersand,
            \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG => TokenKind::Ampersand,
            \T_IS_IDENTICAL => TokenKind::Identical, \T_IS_NOT_IDENTICAL => TokenKind::NotIdentical,
            \T_SPACESHIP => TokenKind::Spaceship, \T_POW_EQUAL => TokenKind::PowAssign,
            \T_SL_EQUAL => TokenKind::ShiftLeftAssign, \T_SR_EQUAL => TokenKind::ShiftRightAssign,
            \T_COALESCE_EQUAL => TokenKind::CoalesceAssign, \T_ELLIPSIS => TokenKind::Ellipsis,
            \T_NULLSAFE_OBJECT_OPERATOR => TokenKind::NullsafeArrow, \T_IS_EQUAL => TokenKind::Equal,
            \T_IS_NOT_EQUAL => TokenKind::NotEqual, \T_IS_SMALLER_OR_EQUAL => TokenKind::LessEqual,
            \T_IS_GREATER_OR_EQUAL => TokenKind::GreaterEqual, \T_PLUS_EQUAL => TokenKind::PlusAssign,
            \T_MINUS_EQUAL => TokenKind::MinusAssign, \T_MUL_EQUAL => TokenKind::MulAssign,
            \T_DIV_EQUAL => TokenKind::DivAssign, \T_MOD_EQUAL => TokenKind::ModAssign,
            \T_CONCAT_EQUAL => TokenKind::ConcatAssign, \T_AND_EQUAL => TokenKind::AndAssign,
            \T_OR_EQUAL => TokenKind::OrAssign, \T_XOR_EQUAL => TokenKind::XorAssign,
            \T_POW => TokenKind::Power, \T_SR => TokenKind::ShiftRight,
            \T_BOOLEAN_AND => TokenKind::BoolAnd, \T_BOOLEAN_OR => TokenKind::BoolOr,
            \T_COALESCE => TokenKind::Coalesce, \T_INC => TokenKind::Increment,
            \T_DEC => TokenKind::Decrement, \T_OBJECT_OPERATOR => TokenKind::Arrow,
            \T_DOUBLE_ARROW => TokenKind::DoubleArrow, \T_PAAMAYIM_NEKUDOTAYIM => TokenKind::DoubleColon,
            \T_ATTRIBUTE => TokenKind::AttributeStart, \T_OPEN_TAG_WITH_ECHO => TokenKind::OpenTagWithEcho,
        ];

        $pipe = \defined('T_PIPE') ? \constant('T_PIPE') : null;
        $void = \defined('T_VOID_CAST') ? \constant('T_VOID_CAST') : null;

        if (\is_int($pipe)) {
            $kinds[$pipe] = TokenKind::PipeForward;
        }

        if (\is_int($void)) {
            $kinds[$void] = TokenKind::CastVoid;
        }

        return $kinds;
    }

    /**
     * Keyword tokens whose spelling PhpLexer maps to the same kind. `yield`
     * is left to special(): PhpLexer may join it with a following `from`.
     *
     * @return array<int, TokenKind>
     */
    private static function keywordKinds(): array
    {
        $kinds = [];

        foreach ([
            [\T_ABSTRACT, 'abstract'], [\T_LOGICAL_AND, 'and'], [\T_ARRAY, 'array'], [\T_AS, 'as'],
            [\T_BREAK, 'break'], [\T_CALLABLE, 'callable'], [\T_CASE, 'case'], [\T_CATCH, 'catch'],
            [\T_CLASS, 'class'], [\T_CLONE, 'clone'], [\T_CONST, 'const'], [\T_CONTINUE, 'continue'],
            [\T_DECLARE, 'declare'], [\T_DEFAULT, 'default'], [\T_DO, 'do'], [\T_ECHO, 'echo'],
            [\T_ELSE, 'else'], [\T_ELSEIF, 'elseif'], [\T_EMPTY, 'empty'], [\T_ENDDECLARE, 'enddeclare'],
            [\T_ENDFOR, 'endfor'], [\T_ENDFOREACH, 'endforeach'], [\T_ENDIF, 'endif'],
            [\T_ENDSWITCH, 'endswitch'], [\T_ENDWHILE, 'endwhile'], [\T_ENUM, 'enum'], [\T_EVAL, 'eval'],
            [\T_EXIT, 'exit'], [\T_EXTENDS, 'extends'], [\T_FINAL, 'final'], [\T_FINALLY, 'finally'],
            [\T_FN, 'fn'], [\T_FOR, 'for'], [\T_FOREACH, 'foreach'], [\T_FUNCTION, 'function'],
            [\T_GLOBAL, 'global'], [\T_GOTO, 'goto'], [\T_IF, 'if'], [\T_IMPLEMENTS, 'implements'],
            [\T_INCLUDE, 'include'], [\T_INCLUDE_ONCE, 'include_once'], [\T_INSTANCEOF, 'instanceof'],
            [\T_INSTEADOF, 'insteadof'], [\T_INTERFACE, 'interface'], [\T_ISSET, 'isset'],
            [\T_LIST, 'list'], [\T_MATCH, 'match'], [\T_NAMESPACE, 'namespace'], [\T_NEW, 'new'],
            [\T_LOGICAL_OR, 'or'], [\T_PRINT, 'print'], [\T_PRIVATE, 'private'],
            [\T_PROTECTED, 'protected'], [\T_PUBLIC, 'public'], [\T_READONLY, 'readonly'],
            [\T_REQUIRE, 'require'], [\T_REQUIRE_ONCE, 'require_once'], [\T_RETURN, 'return'],
            [\T_STATIC, 'static'], [\T_SWITCH, 'switch'], [\T_THROW, 'throw'], [\T_TRAIT, 'trait'],
            [\T_TRY, 'try'], [\T_UNSET, 'unset'], [\T_USE, 'use'], [\T_VAR, 'var'], [\T_WHILE, 'while'],
            [\T_LOGICAL_XOR, 'xor'], [\T_CLASS_C, '__class__'], [\T_DIR, '__dir__'], [\T_FILE, '__file__'],
            [\T_FUNC_C, '__function__'], [\T_LINE, '__line__'], [\T_METHOD_C, '__method__'],
            [\T_NS_C, '__namespace__'], [\T_TRAIT_C, '__trait__'], [\T_PROPERTY_C, '__property__'],
        ] as [$id, $spelling]) {
            $kind = KeywordMap::lookup($spelling);
            \assert($kind !== null); // KeywordMap holds every spelling of this table, and no analyser reads its keys (E-077).
            $kinds[$id] = $kind;
        }

        return $kinds;
    }
}
