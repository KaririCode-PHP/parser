<?php

declare(strict_types=1);

namespace KaririCode\Parser\Token;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Reads the lexer's token generator for the parser: peek ahead, consume,
 * expect a kind, and mark or restore positions for the recovery probes.
 * Tokens are pulled on demand. The default retains history for external
 * consumers; forward-only mode releases consumed tokens except the previous
 * token and the range pinned by active marks.
 *
 * Preconditions: marks are restored or committed in LIFO order. In
 * forward-only mode, reads before retained history return the EOF sentinel;
 * restore only to an active mark.
 *
 * Thread-safety: mutable position; one consumer.
 *
 * Side effects: advances the generator; expect() reports a mismatch to the
 * bag and returns the token it found without consuming it; consume()
 * advances the bag's cascade window.
 *
 * Example:
 *
 *     $cursor = (new PhpLexer())->stream($source, $bag);
 *     $name   = $cursor->expect(TokenKind::Identifier);
 *
 * References: SPEC-003 §P2; ADR-002 (probes). ARFA 1.3 P2: tokens flow from
 * a generator.
 *
 * @api
 */
final class TokenCursor
{
    /** @var array<int, Token> */
    private array $buffer = [];

    private int $nextIndex = 0;

    private int $firstRetained = 0;

    /** Index of the current token; position() reads the same. */
    public private(set) int $position = 0;

    private int $readsUntilCheckpoint = 1024;

    /** @var list<int> */
    private array $marks = [];

    private bool $exhausted = false;

    private ?DiagnosticBag $bag;

    /** Returned once the stream is exhausted, and for positions before the start. */
    private readonly Token $eof;

    // ── Columnar stream (the indexed native path) ────────────────────────
    // Kinds, lexemes and start coordinates per token, Eof last. Token and
    // Span objects are built on first use and cached per index, so every
    // read of one index returns the same objects, as with a token list.

    /** Kinds whose lexeme may hold a newline; every other token ends on its start line. */
    private const array MULTILINE = [
        'LiteralString' => true, 'LiteralEncapsedString' => true, 'InlineHtml' => true,
        'CloseTag' => true, 'KwYieldFrom' => true,
    ];

    /**
     * Kinds of a columnar stream, Eof last; null for a streamed or listed
     * one. Read-only to the parser, which reads `kinds[position]` before
     * falling back to tokenKind(): no call per token on the indexed path.
     *
     * @var list<TokenKind>|null
     */
    public private(set) ?array $kinds = null;

    /**
     * Lexemes of a columnar stream, Eof last; empty for a streamed or listed
     * one. Read-only to the parser, which reads `lexemes[position]` before
     * falling back to tokenLexeme() or rereadTokenLexeme().
     *
     * @var list<string>
     */
    public private(set) array $lexemes = [];

    /** @var list<int> */
    private array $offsets = [];

    /** @var list<int> */
    private array $lines = [];

    /** The source of a columnar stream: columns follow from the last newline. */
    private string $source = '';

    /** @var array<int, Span|null> */
    private array $spans = [];

    /** @var array<int, int> line => offset of its first byte, as columns need it */
    private array $lineStarts = [];

    /** @var array<int, Position|null> */
    private array $starts = [];

    /** @var array<int, Position|null> */
    private array $ends = [];

    /** @param \Generator<int, Token, mixed, mixed> $generator */
    public function __construct(
        private readonly \Generator $generator,
        ?DiagnosticBag $bag = null,
        public readonly ?ResourceBudget $budget = null,
        private readonly bool $retainHistory = true,
    ) {
        $this->eof = new Token(
            kind: TokenKind::Eof,
            lexeme: '',
            span: new Span(new Position(line: 0, column: 0, offset: 0), new Position(line: 0, column: 0, offset: 0)),
        );
        $this->bag = $bag;
    }

    /** @param list<Token> $tokens */
    public static function fromTokens(array $tokens, ?DiagnosticBag $bag = null, ?ResourceBudget $budget = null, bool $retainHistory = true): self
    {
        // The buffer is already exhausted. Do not retain another reference
        // through a generator closure (copy-on-write would pin old tokens).
        $gen = (static function (): \Generator {
            yield from [];
        })();

        $cursor = new self(generator: $gen, bag: $bag, budget: $budget, retainHistory: $retainHistory);
        $cursor->buffer = $tokens;
        $cursor->nextIndex = \count($tokens);
        $cursor->exhausted = true;

        return $cursor;
    }

    /**
     * A whole unbudgeted stream as columns: kinds, lexemes, start offsets
     * and start lines, Eof last, then the source (NativeTokenStream). Start
     * columns follow from the source, end positions from each lexeme.
     * History is retained.
     *
     * @internal
     *
     * @param array{list<TokenKind>, list<string>, list<int>, list<int>, string} $columns
     */
    public static function fromColumns(array $columns, ?DiagnosticBag $bag = null): self
    {
        $cursor = self::fromTokens(tokens: [], bag: $bag);
        [$cursor->kinds, $cursor->lexemes, $cursor->offsets, $cursor->lines, $cursor->source] = $columns;
        $cursor->nextIndex = \count($cursor->kinds);

        // Packed from the start: the caches fill sparsely, by token index.
        $cursor->spans = $cursor->starts = $cursor->ends = \array_fill(start_index: 0, count: $cursor->nextIndex, value: null);

        return $cursor;
    }

    // ── Navigation ───────────────────────────────────────────────────────

    /** @phpstan-impure result depends on the cursor position */
    public function peek(int $offset = 0): Token
    {
        $target = $this->position + $offset;
        if ($target >= $this->nextIndex) {
            $this->fillTo($target);
        }

        $token = $this->buffer[$target] ?? ($this->kinds === null ? $this->eof : $this->materialize($target));

        // Lookahead and recovery can revisit buffered tokens without pulling
        // the generator. Cancellation must remain observable in that case.
        if ($this->budget !== null && --$this->readsUntilCheckpoint === 0) {
            $this->readsUntilCheckpoint = 1024;
            $this->budget->checkpoint($token->span);
        }

        return $token;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function consume(): Token
    {
        // Unbudgeted reads of buffered tokens skip peek(): no fill, no
        // checkpoint to count (the hot path of every parse).
        $token = $this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek();
        ++$this->position;

        if (!$this->retainHistory) {
            $this->releaseHistory();
        }

        // ADR-002 §5: the cascade window is measured in consumed tokens.
        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return $token;
    }

    /**
     * Consumes next token if it matches $kind; emits diagnostic if not.
     * M-07: never returns silently on mismatch.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function expect(TokenKind $kind): Token
    {
        $token = $this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek();

        if ($token->kind === $kind) {
            return $this->consume();
        }

        // Emit diagnostic for unexpected token
        $this->bag?->error(
            code: DiagnosticCode::UNEXPECTED_TOKEN,
            pass: PassKind::Parse,
            message: "Expected '{$kind->name}', got '{$token->kind->name}'",
            span: $token->span,
        );
        $this->bag?->suppressCascade(10, DiagnosticCode::UNEXPECTED_TOKEN);

        return $token;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function check(TokenKind $kind): bool
    {
        if ($this->kinds !== null) {
            return ($this->kinds[$this->position] ?? TokenKind::Eof) === $kind;
        }

        return ($this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek())->kind === $kind;
    }

    public function match(TokenKind $kind): ?Token
    {
        $current = $this->kinds === null
            ? ($this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek())->kind
            : $this->kinds[$this->position] ?? TokenKind::Eof;

        return $current === $kind ? $this->consume() : null;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function isAtEnd(): bool
    {
        if ($this->kinds !== null) {
            return ($this->kinds[$this->position] ?? TokenKind::Eof) === TokenKind::Eof;
        }

        return ($this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek())->kind === TokenKind::Eof;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function current(): Token
    {
        return $this->budget === null && isset($this->buffer[$this->position]) ? $this->buffer[$this->position] : $this->peek();
    }

    // ── Kind-level reads (the parser's hot path) ─────────────────────────
    //
    // Each reads exactly what the Token-returning call it replaces reads,
    // so streamed and budgeted cursors observe the same peeks and
    // checkpoints; a columnar stream answers from its columns without
    // building a Token.

    /**
     * Kind of the current token; current()->kind.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function kind(): TokenKind
    {
        return $this->kinds === null ? $this->current()->kind : $this->kinds[$this->position] ?? TokenKind::Eof;
    }

    /**
     * The fallback of an inline column read, `kinds[position] ?? tokenKind()`:
     * current()->kind on a streamed or listed cursor, Eof on a columnar one,
     * whose column misses only past its end. Not a substitute for kind().
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function tokenKind(): TokenKind
    {
        return $this->kinds === null ? $this->current()->kind : TokenKind::Eof;
    }

    /**
     * The fallback of `lexemes[position] ?? tokenLexeme()`: current()->lexeme
     * on a streamed or listed cursor, '' past a columnar stream's end.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function tokenLexeme(): string
    {
        return $this->kinds === null ? $this->current()->lexeme : '';
    }

    /**
     * The fallback of `lexemes[position] ?? rereadTokenLexeme()`: what
     * rereadLexeme() returns on a streamed or listed cursor, '' past a
     * columnar stream's end.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function rereadTokenLexeme(): string
    {
        return $this->kinds === null ? $this->reread()->lexeme : '';
    }

    /**
     * Kind of the token $offset ahead; peek($offset)->kind.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function peekKind(int $offset): TokenKind
    {
        return $this->kinds === null ? $this->peek($offset)->kind : $this->kinds[$this->position + $offset] ?? TokenKind::Eof;
    }

    /**
     * Lexeme of the token $offset ahead; peek($offset)->lexeme.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function peekLexeme(int $offset): string
    {
        return $this->kinds === null ? $this->peek($offset)->lexeme : $this->lexemes[$this->position + $offset] ?? '';
    }

    /**
     * Lexeme of the current token; current()->lexeme.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function lexeme(): string
    {
        return $this->kinds === null ? $this->current()->lexeme : $this->lexemes[$this->position] ?? '';
    }

    /**
     * Span of the current token; current()->span.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function currentSpan(): Span
    {
        return $this->kinds === null ? $this->current()->span : $this->spans[$this->position] ?? $this->columnSpan($this->position);
    }

    /**
     * Span of the last consumed token; previous()->span.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function previousSpan(): Span
    {
        if ($this->kinds === null) {
            return $this->previous()->span;
        }

        $index = $this->position - 1;

        return $this->spans[$index] ?? $this->columnSpan($index);
    }

    /** Consumes the current token, as consume() does, and discards it. */
    public function advance(): void
    {
        if ($this->kinds === null) {
            $this->consume();

            return;
        }

        ++$this->position;
        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }
    }

    /**
     * advance() for a condition: `kind() === $x && step()` consumes the
     * token as accept($x) does.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function step(): bool
    {
        $this->advance();

        return true;
    }

    /**
     * Consumes the current token and returns its span; consume()->span.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function consumeSpan(): Span
    {
        if ($this->kinds === null) {
            return $this->consume()->span;
        }

        $index = $this->position++;

        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return $this->spans[$index] ?? $this->columnSpan($index);
    }

    /**
     * Consumes the current token and returns its lexeme; consume()->lexeme.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function consumeLexeme(): string
    {
        if ($this->kinds === null) {
            return $this->consume()->lexeme;
        }

        $lexeme = $this->lexemes[$this->position] ?? '';
        ++$this->position;
        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return $lexeme;
    }

    /**
     * Lexeme of the last consumed token; previous()->lexeme.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function previousLexeme(): string
    {
        return $this->kinds === null ? $this->previous()->lexeme : $this->lexemes[$this->position - 1] ?? '';
    }

    /**
     * The token $offset ahead again, without counting another read: what a
     * peek($offset), kind() or current() call at the same position just
     * returned.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function reread(int $offset = 0): Token
    {
        $index = $this->position + $offset;

        return $this->buffer[$index] ?? ($this->kinds === null ? $this->eof : $this->materialize($index));
    }

    /**
     * reread()->lexeme: the lexeme of the current token, read just before.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function rereadLexeme(): string
    {
        return $this->kinds === null ? $this->reread()->lexeme : $this->lexemes[$this->position] ?? '';
    }

    /**
     * reread()->span: the span of the current token, read just before.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function rereadSpan(): Span
    {
        return $this->kinds === null ? $this->reread()->span : $this->spans[$this->position] ?? $this->columnSpan($this->position);
    }

    /**
     * Kind of the last consumed token; previous()->kind.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function previousKind(): TokenKind
    {
        return $this->kinds === null ? $this->previous()->kind : $this->kinds[$this->position - 1] ?? TokenKind::Eof;
    }

    /**
     * match($kind) !== null.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function accept(TokenKind $kind): bool
    {
        if ($this->kinds === null) {
            return $this->match($kind) !== null;
        }

        if (($this->kinds[$this->position] ?? TokenKind::Eof) !== $kind) {
            return false;
        }

        ++$this->position;
        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return true;
    }

    /** expect($kind), discarding the token. */
    public function expectKind(TokenKind $kind): void
    {
        if ($this->kinds === null || ($this->kinds[$this->position] ?? TokenKind::Eof) !== $kind) {
            $this->expect($kind);

            return;
        }

        ++$this->position;
        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }
    }

    /**
     * expect($kind)->span.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function expectSpan(TokenKind $kind): Span
    {
        if ($this->kinds === null || ($this->kinds[$this->position] ?? TokenKind::Eof) !== $kind) {
            return $this->expect($kind)->span;
        }

        return $this->consumeSpan();
    }

    // ── Span handles ─────────────────────────────────────────────────────
    //
    // A handle stands for one token's span: the Span itself on a streamed
    // or listed cursor, the token index on a columnar one. join() merges
    // two handles (or spans) exactly as Span::merge() merges their spans,
    // and a columnar cursor builds only the positions the result keeps —
    // most tokens that start or end a node never need a Span of their own.

    /**
     * consume()->span, as a handle.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function consumeHandle(): Span|int
    {
        if ($this->kinds === null) {
            return $this->consume()->span;
        }

        ++$this->position;

        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return $this->position - 1;
    }

    /**
     * current()->span, as a handle.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function currentHandle(): Span|int
    {
        return $this->kinds === null ? $this->current()->span : $this->position;
    }

    /**
     * previous()->span, as a handle.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function previousHandle(): Span|int
    {
        return $this->kinds === null ? $this->previous()->span : $this->position - 1;
    }

    /**
     * expect($kind)->span, as a handle: the consumed token, or the unexpected one.
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function expectHandle(TokenKind $kind): Span|int
    {
        if ($this->kinds === null || ($this->kinds[$this->position] ?? TokenKind::Eof) !== $kind) {
            $span = $this->expect($kind)->span;

            return $this->kinds === null ? $span : $this->position;
        }

        ++$this->position;

        if ($this->bag?->cascadeRemaining > 0) {
            $this->tickCascade();
        }

        return $this->position - 1;
    }

    /**
     * Span::merge() of two handles' spans. On a columnar cursor only the
     * positions the result keeps are built: a token's position is created
     * once, whichever span asks for it.
     */
    public function join(Span|int $a, Span|int $b): Span
    {
        if (!\is_int($a)) {
            if (!\is_int($b)) {
                return Span::merge($a, $b);
            }

            if (!isset($this->kinds[$b])) {
                return Span::merge($a, $this->eof->span);
            }

            // A node, then a token: most often the token closing it.
            $bStart = $this->offsets[$b];
            $bEnd   = $bStart + \strlen($this->lexemes[$b]);

            return new Span(
                $a->start->offset <= $bStart ? $a->start : $this->starts[$b] ?? $this->startOf($b),
                $a->end->offset >= $bEnd ? $a->end : $this->ends[$b] ?? $this->endOf($b),
            );
        }

        if (!isset($this->kinds[$a])) {
            return $this->join($this->eof->span, $b);
        }

        // Tokens do not overlap and only Eof is empty: a token before a
        // non-empty one starts first and ends no later than it starts.
        if (\is_int($b) && $a < $b && ($this->lexemes[$b] ?? '') !== '') {
            return new Span($this->starts[$a] ?? $this->startOf($a), $this->ends[$b] ?? $this->endOf($b));
        }

        $aStart = $this->offsets[$a];
        $aEnd   = $aStart + \strlen($this->lexemes[$a]);

        if (!\is_int($b)) {
            // A token, then a node: most often the keyword opening it.
            return new Span(
                $aStart <= $b->start->offset ? $this->starts[$a] ?? $this->startOf($a) : $b->start,
                $aEnd >= $b->end->offset ? $this->ends[$a] ?? $this->endOf($a) : $b->end,
            );
        }

        if (!isset($this->kinds[$b])) {
            $span = $this->eof->span;

            return new Span(
                $aStart <= $span->start->offset ? $this->starts[$a] ?? $this->startOf($a) : $span->start,
                $aEnd >= $span->end->offset ? $this->ends[$a] ?? $this->endOf($a) : $span->end,
            );
        }

        $bStart = $this->offsets[$b];
        $bEnd   = $bStart + \strlen($this->lexemes[$b]);

        return new Span(
            $aStart <= $bStart ? $this->starts[$a] ?? $this->startOf($a) : $this->starts[$b] ?? $this->startOf($b),
            $aEnd >= $bEnd ? $this->ends[$a] ?? $this->endOf($a) : $this->ends[$b] ?? $this->endOf($b),
        );
    }

    /** The span a handle stands for. */
    public function spanOf(Span|int $handle): Span
    {
        return \is_int($handle) ? $this->spans[$handle] ?? $this->columnSpan($handle) : $handle;
    }

    // ── Mark / Restore (ADR-002 probes) ──────────────────────────────────

    public function mark(): int
    {
        $this->marks[] = $this->position;

        return $this->position;
    }

    public function restore(int $mark): void
    {
        if (!$this->retainHistory && ($this->marks === [] || $this->marks[\array_key_last($this->marks)] !== $mark)) {
            throw new \LogicException('Restore requires the most recent active mark');
        }

        $this->position = $mark;
        \array_pop($this->marks);
        $this->releaseHistory();
    }

    public function commit(): void
    {
        if (!$this->retainHistory && $this->marks === []) {
            throw new \LogicException('Commit requires an active mark');
        }

        \array_pop($this->marks);
        $this->releaseHistory();
    }

    /**
     * Last consumed token (EOF sentinel before the first consume).
     *
     * @phpstan-impure result depends on the cursor position
     */
    public function previous(): Token
    {
        return $this->buffer[$this->position - 1] ?? ($this->kinds === null ? $this->eof : $this->materialize($this->position - 1));
    }

    public function position(): int
    {
        return $this->position;
    }

    public function budget(): ?ResourceBudget
    {
        return $this->budget;
    }

    public function bag(): ?DiagnosticBag
    {
        return $this->bag;
    }

    /** Number of token objects held by the cursor, excluding its sentinel. */
    public function bufferedCount(): int
    {
        return \count($this->buffer);
    }

    private function releaseHistory(): void
    {
        if ($this->retainHistory) {
            return;
        }

        $oldest = $this->marks === [] ? $this->position : \min($this->position, \min($this->marks));
        $keepFrom = \max(0, $oldest - 1);

        while ($this->firstRetained < $keepFrom && $this->firstRetained < $this->nextIndex) {
            unset($this->buffer[$this->firstRetained]);
            ++$this->firstRetained;
        }
    }

    // ── Columnar materialisation ─────────────────────────────────────────

    private function materialize(int $index): Token
    {
        if (!isset($this->kinds[$index])) {
            return $this->eof;
        }

        return $this->buffer[$index] = new Token(kind: $this->kinds[$index], lexeme: $this->lexemes[$index], span: $this->spans[$index] ?? $this->columnSpan($index));
    }

    /**
     * The span of token $index, built once; the sentinel's outside the
     * stream. Callers have found no cached span for $index.
     */
    private function columnSpan(int $index): Span
    {
        // A list has no negative keys: one isset bounds the index.
        if (!isset($this->kinds[$index])) {
            return $this->eof->span;
        }

        // startOf() and endOf() inline: most spans are a leaf's first.
        $offset = $this->offsets[$index];
        $line   = $this->lines[$index];
        $column = $offset - ($this->lineStarts[$line] ?? $this->lineStart($line, $offset));
        $start  = $this->starts[$index] ??= new Position(line: $line, column: $column, offset: $offset);

        if (!isset($this->ends[$index])) {
            $lexeme = $this->lexemes[$index];
            $length = \strlen($lexeme);
            $nl     = isset(self::MULTILINE[$this->kinds[$index]->name]) ? \strrpos($lexeme, "\n") : false;

            $this->ends[$index] = $nl === false
                ? new Position(line: $line, column: $column + $length, offset: $offset + $length)
                : new Position(line: $line + \substr_count($lexeme, "\n"), column: $length - $nl - 1, offset: $offset + $length);
        }

        return $this->spans[$index] = new Span($start, $this->ends[$index]);
    }

    /** Start position of in-stream token $index, built once. */
    private function startOf(int $index): Position
    {
        $offset = $this->offsets[$index];
        $line   = $this->lines[$index];

        return $this->starts[$index] = new Position(line: $line, column: $offset - ($this->lineStarts[$line] ?? $this->lineStart($line, $offset)), offset: $offset);
    }

    /** The cascade check's cold path: runs only while a cascade is open. */
    private function tickCascade(): void
    {
        $this->bag?->tickCascade();
    }

    /** End position of in-stream token $index, built once. */
    private function endOf(int $index): Position
    {
        $lexeme = $this->lexemes[$index];
        $offset = $this->offsets[$index];
        $line   = $this->lines[$index];
        $length = \strlen($lexeme);
        $nl     = isset(self::MULTILINE[($this->kinds[$index] ?? $this->eof->kind)->name]) ? \strrpos($lexeme, "\n") : false;

        if ($nl !== false) {
            return $this->ends[$index] = new Position(line: $line + \substr_count($lexeme, "\n"), column: $length - $nl - 1, offset: $offset + $length);
        }

        return $this->ends[$index] = new Position(line: $line, column: $offset - ($this->lineStarts[$line] ?? $this->lineStart($line, $offset)) + $length, offset: $offset + $length);
    }

    /** Offset of the first byte of $line, which holds $offset; cached per line. */
    private function lineStart(int $line, int $offset): int
    {
        $newline = $offset === 0 ? false : \strrpos(haystack: $this->source, needle: "\n", offset: $offset - \strlen($this->source) - 1);

        return $this->lineStarts[$line] = $newline === false ? 0 : $newline + 1;
    }

    // ── Internal buffering ───────────────────────────────────────────────

    private function fillTo(int $target): void
    {
        if ($this->exhausted) {
            return;
        }

        while ($this->nextIndex <= $target) {
            $token = $this->generator->valid() ? $this->generator->current() : null;

            if (!$token instanceof Token) {
                $this->exhausted = true;
                $this->buffer[$this->nextIndex++] = $this->eof;

                return;
            }

            $this->buffer[$this->nextIndex++] = $token;
            $this->generator->next();
        }
    }
}
