<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

/**
 * Marks a point in the source: line counted from 1, column and offset in
 * bytes counted from 0.
 *
 * Preconditions: values come from the lexer; not validated.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\ValueObject\Position;
 *
 * $start = new Position(line: 3, column: 4, offset: 27);
 *
 * assert($start->line === 3 && $start->column === 4 && $start->offset === 27);
 * ```
 *
 * References: PhpLexer counts positions; LspDiagnosticBridge converts them
 * to LSP positions. ARFA 1.3 P1: values, not
 * references.
 *
 * @api
 */
final readonly class Position
{
    public function __construct(
        public int $line,
        public int $column,
        public int $offset,
    ) {}
}
