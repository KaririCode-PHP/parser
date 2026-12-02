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
 */
final class TokenCursor
{
    /** @var array<int, Token> */
    private array $buffer = [];

    private int $nextIndex = 0;

    private int $firstRetained = 0;

    private int $position = 0;

    private int $readsUntilCheckpoint = 1024;

    /** @var list<int> */
    private array $marks = [];

    private bool $exhausted = false;

    private ?DiagnosticBag $bag;

    /** Returned once the stream is exhausted, and for positions before the start. */
    private readonly Token $eof;

    /** @param \Generator<int, Token, mixed, mixed> $generator */
    public function __construct(
        private readonly \Generator $generator,
        ?DiagnosticBag $bag = null,
        private readonly ?ResourceBudget $budget = null,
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

    // ── Navigation ───────────────────────────────────────────────────────

    public function peek(int $offset = 0): Token
    {
        $target = $this->position + $offset;
        if (!$this->exhausted && $target >= $this->nextIndex) {
            $this->fillTo($target);
        }

        $token = $this->buffer[$target] ?? $this->eof;

        // Lookahead and recovery can revisit buffered tokens without pulling
        // the generator. Cancellation must remain observable in that case.
        if ($this->budget !== null && --$this->readsUntilCheckpoint === 0) {
            $this->readsUntilCheckpoint = 1024;
            $this->budget->checkpoint($token->span);
        }

        return $token;
    }

    public function consume(): Token
    {
        return $this->advance($this->peek());
    }

    private function advance(Token $token): Token
    {
        ++$this->position;
        // A live oldest mark already pins the retained prefix. Only
        // restore/commit can move that boundary while a mark is active.
        if (!$this->retainHistory && $this->marks === []) {
            $keepFrom = $this->position - 1;
            if ($this->firstRetained < $keepFrom && $this->firstRetained < $this->nextIndex) {
                unset($this->buffer[$this->firstRetained]);
                ++$this->firstRetained;
            }
        }

        // ADR-002 §5: the cascade window is measured in consumed tokens.
        $this->bag?->tickCascade();

        return $token;
    }

    /**
     * Consumes next token if it matches $kind; emits diagnostic if not.
     * M-07: never returns silently on mismatch.
     */
    public function expect(TokenKind $kind): Token
    {
        $token = $this->peek();

        if ($token->kind === $kind) {
            // The budgeted path must preserve both original reads.
            return $this->budget === null ? $this->advance($token) : $this->consume();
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
        return $this->peek()->kind === $kind;
    }

    public function match(TokenKind $kind): ?Token
    {
        $token = $this->peek();
        if ($token->kind === $kind) {
            return $this->budget === null ? $this->advance($token) : $this->consume();
        }

        return null;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function isAtEnd(): bool
    {
        return $this->peek()->kind === TokenKind::Eof;
    }

    /** @phpstan-impure result depends on the cursor position */
    public function current(): Token
    {
        return $this->peek();
    }

    // ── Mark / Restore (ADR-002 probes) ──────────────────────────────────

    public function mark(): int
    {
        $this->marks[] = $this->position;

        return $this->position;
    }

    public function restore(int $mark): void
    {
        if (!$this->retainHistory && ($this->marks === [] || $this->marks[array_key_last($this->marks)] !== $mark)) {
            throw new \LogicException('Restore requires the most recent active mark');
        }

        $this->position = $mark;
        array_pop($this->marks);
        $this->releaseHistory();
    }

    public function commit(): void
    {
        if (!$this->retainHistory && $this->marks === []) {
            throw new \LogicException('Commit requires an active mark');
        }

        array_pop($this->marks);
        $this->releaseHistory();
    }

    /** Last consumed token (EOF sentinel before the first consume). */
    public function previous(): Token
    {
        return $this->buffer[$this->position - 1] ?? $this->eof;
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

        $oldest = $this->marks === [] ? $this->position : min($this->position, min($this->marks));
        $keepFrom = max(0, $oldest - 1);

        while ($this->firstRetained < $keepFrom && $this->firstRetained < $this->nextIndex) {
            unset($this->buffer[$this->firstRetained]);
            ++$this->firstRetained;
        }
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
