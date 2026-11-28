<?php

declare(strict_types=1);

namespace KaririCode\Parser\Token;

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Reads the lexer's token generator for the parser: peek ahead, consume,
 * expect a kind, and mark or restore positions for the recovery probes.
 * Tokens are pulled only when a read reaches them.
 *
 * Preconditions: a mark is restored or committed by the code that set it.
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
    /** @var list<Token> */
    private array $buffer = [];

    private int $position = 0;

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
    ) {
        $this->eof = new Token(
            TokenKind::Eof,
            '',
            new Span(new Position(0, 0, 0), new Position(0, 0, 0)),
        );
        $this->bag = $bag;
    }

    /** @param list<Token> $tokens */
    public static function fromTokens(array $tokens, ?DiagnosticBag $bag = null): self
    {
        $gen = (static function () use ($tokens): \Generator {
            yield from $tokens;
        })();

        $cursor = new self($gen, $bag);
        $cursor->buffer = $tokens;
        $cursor->exhausted = true;

        return $cursor;
    }

    // ── Navigation ───────────────────────────────────────────────────────

    public function peek(int $offset = 0): Token
    {
        $target = $this->position + $offset;
        $this->fillTo($target);

        return $this->buffer[$target] ?? $this->eof;
    }

    public function consume(): Token
    {
        $token = $this->peek();
        ++$this->position;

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
            return $this->consume();
        }

        // Emit diagnostic for unexpected token
        $this->bag?->error(
            DiagnosticCode::UNEXPECTED_TOKEN,
            PassKind::Parse,
            "Expected '{$kind->name}', got '{$token->kind->name}' at {$token->span->start->line}:{$token->span->start->column}",
            $token->span,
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
        if ($this->peek()->kind === $kind) {
            return $this->consume();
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
        $this->position = $mark;
        array_pop($this->marks);
    }

    public function commit(): void
    {
        array_pop($this->marks);
    }

    // ── Skip trivia ──────────────────────────────────────────────────────

    public function skipTrivia(): void
    {
        while ($this->peek()->isOneOf(
            TokenKind::Whitespace,
            TokenKind::Comment,
            TokenKind::DocComment,
        )) {
            $this->consume();
        }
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

    public function bag(): ?DiagnosticBag
    {
        return $this->bag;
    }

    // ── Internal buffering ───────────────────────────────────────────────

    private function fillTo(int $target): void
    {
        while (\count($this->buffer) <= $target && !$this->exhausted) {
            $token = $this->generator->valid() ? $this->generator->current() : null;

            if ($token instanceof Token) {
                $this->buffer[] = $token;
                $this->generator->next();
            } else {
                $this->exhausted = true;
                $this->buffer[] = $this->eof;
            }
        }
    }
}
