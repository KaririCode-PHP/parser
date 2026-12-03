<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

/**
 * Keys the comments of one source by the index of the token that follows
 * them, the token a construct starting there would claim them from. The
 * native projection loads the whole map; a streaming lexer records each
 * comment as pending until its consumer counts the next token.
 *
 * Preconditions: one lexer run fills the buffer, in source order; a
 * consumer of PhpLexer calls attachPending() with the index of each token
 * it receives while comments are pending.
 *
 * Thread-safety: not thread-safe; one parse owns one buffer.
 *
 * Side effects: none beyond its own state.
 *
 * Example:
 *
 *     $comments = new CommentBuffer();
 *     $columns  = (new NativeTokenStream())->columns(source: $source, comments: $comments);
 *     $leading  = isset($comments->byToken[$i]) ? $comments->take($i) : [];
 *
 * References: ADR-015 (comments in the AST).
 *
 * @internal
 */
final class CommentBuffer
{
    /**
     * Comments not yet claimed, by the index of the token after them: start
     * offset, text, line and column of each, in source order. Read-only to
     * the parser, which tests `isset(byToken[position])` before take().
     *
     * @var array<int, list<array{int, string, int, int}>>
     */
    public private(set) array $byToken = [];

    /**
     * Comments recorded since the consumer last counted a token.
     *
     * @var list<array{int, string, int, int}>
     */
    public private(set) array $pending = [];

    /** Appends one comment, as a streaming lexer passes it: its text and where it starts. */
    public function record(int $start, string $text, int $line, int $column): void
    {
        $this->pending[] = [$start, $text, $line, $column];
    }

    /** The pending comments precede the token at $index. */
    public function attachPending(int $index): void
    {
        $this->byToken[$index] = $this->pending;
        $this->pending         = [];
    }

    /**
     * Moves the comments before the token at $from behind those before the
     * token at $into, an earlier index: one construct claims both.
     */
    public function merge(int $from, int $into): void
    {
        if (isset($this->byToken[$from])) {
            $this->byToken[$into] = [...$this->byToken[$into] ?? [], ...$this->byToken[$from]];
            unset($this->byToken[$from]);
        }
    }

    /**
     * Replaces the map with that of a whole source, lexed at once.
     *
     * @param array<int, list<array{int, string, int, int}>> $byToken
     */
    public function load(array $byToken): void
    {
        $this->byToken = $byToken;
    }

    /**
     * The entries of the comments before the token at $index, handed out
     * once; none when there are none or they were taken. Node::comments()
     * turns them into Comment values when asked: a parse builds no object
     * per comment.
     *
     * @return list<array{int, string, int, int}>
     */
    public function take(int $index): array
    {
        $entries = $this->byToken[$index] ?? [];
        unset($this->byToken[$index]);

        return $entries;
    }

    /**
     * The entries of the comments before the tokens from $from to $to, in
     * source order, each handed out once: one construct claims the comments
     * between its parts.
     *
     * @return list<array{int, string, int, int}>
     */
    public function takeRange(int $from, int $to): array
    {
        $entries = [];

        for ($index = $from; $index <= $to; ++$index) {
            if (isset($this->byToken[$index])) {
                $entries = [...$entries, ...$this->byToken[$index]];
                unset($this->byToken[$index]);
            }
        }

        return $entries;
    }
}
