<?php

declare(strict_types=1);

namespace KaririCode\Parser\Token;

use KaririCode\Parser\ValueObject\Token;

// ── Token Buffer — Circular Ring ─────────────────────────────────────
//
// ADR-008 §2, GAP-2. O(1) push via modular pointer; replaces
// array_shift() O(n) reindex. Used by CPCT+ error-recovery probes
// for efficient rollback (ADR-002).

final class TokenBuffer
{
    /** @var array<int, Token|null> ring slots indexed 0..capacity-1 */
    private array $slots;

    private int $head  = 0;
    private int $tail  = 0;
    private int $count = 0;

    public function __construct(
        private readonly int $capacity = 10,
    ) {
        $this->slots = array_fill(0, $this->capacity, null);
    }

    public function push(Token $token): void
    {
        $this->slots[$this->tail] = $token;
        $this->tail = ($this->tail + 1) % $this->capacity;

        if ($this->count < $this->capacity) {
            ++$this->count;
        } else {
            $this->head = ($this->head + 1) % $this->capacity;
        }
    }

    public function get(int $offset): ?Token
    {
        if ($offset < 0 || $offset >= $this->count) {
            return null;
        }

        return $this->slots[($this->head + $offset) % $this->capacity];
    }

    public function count(): int
    {
        return $this->count;
    }

    public function clear(): void
    {
        $this->head = $this->tail = $this->count = 0;
    }

    public function last(): ?Token
    {
        if ($this->count === 0) {
            return null;
        }

        return $this->slots[($this->tail - 1 + $this->capacity) % $this->capacity];
    }
}
