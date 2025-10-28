<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\Lexer\Token;
use KaririCode\Parser\Lexer\TokenType;
use KaririCode\Parser\Position;
use RuntimeException;

/**
 * Efficient token stream for parser consumption with lookahead support.
 *
 * Performance: O(1) access, O(1) lookahead, minimal memory overhead.
 */
final class TokenStream
{
    private int $position = 0;

    private readonly int $count;

    /**
     * @param array<Token> $tokens
     */
    public function __construct(
        private readonly array $tokens,
    ) {
        $this->count = count($tokens);
    }

    public function current(): Token
    {
        return $this->tokens[$this->position] ?? $this->eof();
    }

    public function next(): Token
    {
        $this->position++;

        return $this->current();
    }

    public function peek(int $offset = 1): Token
    {
        $index = $this->position + $offset;

        return $this->tokens[$index] ?? $this->eof();
    }

    public function consume(TokenType $expected): Token
    {
        $token = $this->current();

        if (!$token->is($expected)) {
            throw new RuntimeException(
                "Expected {$expected->value}, got {$token->type()->value} at {$token->position()}",
            );
        }

        $this->next();

        return $token;
    }

    public function match(TokenType ...$types): ?Token
    {
        $token = $this->current();

        if ($token->isOneOf(...$types)) {
            $this->next();

            return $token;
        }

        return null;
    }

    public function skipTrivia(): void
    {
        while ($this->current()->isTrivia()) {
            $this->next();
        }
    }

    public function isEof(): bool
    {
        return $this->position >= $this->count || $this->current()->isEof();
    }

    public function reset(): void
    {
        $this->position = 0;
    }

    public function seek(int $position): void
    {
        $this->position = max(0, min($position, $this->count - 1));
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function remaining(): int
    {
        return max(0, $this->count - $this->position);
    }

    private function eof(): Token
    {
        return $this->tokens[$this->count - 1] ?? Token::eof(
            new Position(1, 1, 1, 1),
        );
    }
}
