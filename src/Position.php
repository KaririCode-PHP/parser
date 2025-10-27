<?php

declare(strict_types=1);

namespace KaririCode\Parser;

use KaririCode\Parser\Contract\Position as PositionContract;

/**
 * Immutable position implementation with precise line/column tracking.
 *
 * Position tracks the exact location of tokens and AST nodes in source code,
 * enabling:
 * - Precise error reporting: "Syntax error at User.php:42:15"
 * - IDE integration: Jump-to-definition, hover tooltips, diagnostics
 * - Code formatters: Preserve original whitespace and formatting
 * - Diff tools: Compare ASTs across versions with source mapping
 * - Debugging: Map AST nodes back to source for analysis
 *
 * Design Decisions:
 * - Immutable: Positions never change after creation (thread-safe)
 * - 1-indexed: Lines and columns start at 1 (human-friendly, editor standard)
 * - Inclusive: End positions include the last character
 * - Optional file: Supports single-file and multi-file parsing contexts
 *
 * Memory Profile:
 * - Size: ~80 bytes per position (4 integers + 1 string reference + overhead)
 * - Optimization: File paths are shared via string interning (PHP automatic)
 * - Trade-off: 33% more memory than integer-only positions, but debugging power is worth it
 *
 * @example Single-line Token
 * ```php
 * // Token: $user (5 characters)
 * $pos = new Position(
 *     startLine: 10,
 *     startColumn: 5,
 *     endLine: 10,
 *     endColumn: 9,  // Inclusive: columns 5-9 = 5 chars
 *     file: 'User.php'
 * );
 * ```
 *
 * @example Multi-line Block
 * ```php
 * // Function spanning lines 20-35
 * $pos = new Position(
 *     startLine: 20,
 *     startColumn: 1,
 *     endLine: 35,
 *     endColumn: 5,
 *     file: 'UserRepository.php'
 * );
 * ```
 *
 * @package KaririCode\Parser
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
final readonly class Position implements PositionContract
{
    /**
     * Creates a new immutable position.
     *
     * @param int $startLine Starting line (1-indexed)
     * @param int $startColumn Starting column (1-indexed)
     * @param int $endLine Ending line (1-indexed, inclusive)
     * @param int $endColumn Ending column (1-indexed, inclusive)
     * @param string|null $file Optional file path
     *
     * @throws \InvalidArgumentException If positions are invalid
     */
    public function __construct(
        private int $startLine,
        private int $startColumn,
        private int $endLine,
        private int $endColumn,
        private ?string $file = null,
    ) {
        $this->validate();
    }

    /**
     * Validates position consistency.
     *
     * Ensures:
     * - Lines and columns are positive (>= 1)
     * - End position is after or equal to start position
     *
     * @throws \InvalidArgumentException If validation fails
     */
    private function validate(): void
    {
        if ($this->startLine < 1) {
            throw new \InvalidArgumentException("Start line must be >= 1, got {$this->startLine}");
        }

        if ($this->startColumn < 1) {
            throw new \InvalidArgumentException("Start column must be >= 1, got {$this->startColumn}");
        }

        if ($this->endLine < 1) {
            throw new \InvalidArgumentException("End line must be >= 1, got {$this->endLine}");
        }

        if ($this->endColumn < 1) {
            throw new \InvalidArgumentException("End column must be >= 1, got {$this->endColumn}");
        }

        if ($this->endLine < $this->startLine) {
            throw new \InvalidArgumentException(
                "End line ({$this->endLine}) cannot be before start line ({$this->startLine})"
            );
        }

        if ($this->endLine === $this->startLine && $this->endColumn < $this->startColumn) {
            throw new \InvalidArgumentException(
                "End column ({$this->endColumn}) cannot be before start column ({$this->startColumn}) on same line"
            );
        }
    }

    #[\Override]
    public function startLine(): int
    {
        return $this->startLine;
    }

    #[\Override]
    public function startColumn(): int
    {
        return $this->startColumn;
    }

    #[\Override]
    public function endLine(): int
    {
        return $this->endLine;
    }

    #[\Override]
    public function endColumn(): int
    {
        return $this->endColumn;
    }

    #[\Override]
    public function file(): ?string
    {
        return $this->file;
    }

    #[\Override]
    public function isMultiLine(): bool
    {
        return $this->endLine > $this->startLine;
    }

    #[\Override]
    public function contains(PositionContract $other): bool
    {
        // Different files cannot contain each other
        if ($this->file !== $other->file()) {
            return false;
        }

        // Check start position: this.start <= other.start
        if ($this->startLine > $other->startLine()) {
            return false;
        }

        if ($this->startLine === $other->startLine() && $this->startColumn > $other->startColumn()) {
            return false;
        }

        // Check end position: this.end >= other.end
        if ($this->endLine < $other->endLine()) {
            return false;
        }

        if ($this->endLine === $other->endLine() && $this->endColumn < $other->endColumn()) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function overlaps(PositionContract $other): bool
    {
        // Different files cannot overlap
        if ($this->file !== $other->file()) {
            return false;
        }

        // Check if this ends before other starts (no overlap)
        if ($this->endLine < $other->startLine()) {
            return false;
        }

        if ($this->endLine === $other->startLine() && $this->endColumn < $other->startColumn()) {
            return false;
        }

        // Check if other ends before this starts (no overlap)
        if ($other->endLine() < $this->startLine) {
            return false;
        }

        if ($other->endLine() === $this->startLine && $other->endColumn() < $this->startColumn) {
            return false;
        }

        // If neither ends before the other starts, they must overlap
        return true;
    }

    #[\Override]
    public function merge(PositionContract $other): static
    {
        if ($this->file !== $other->file()) {
            throw new \InvalidArgumentException(
                'Cannot merge positions from different files: '
                    . "'{$this->file}' and '{$other->file()}'"
            );
        }

        // Find earliest start
        $startLine = min($this->startLine, $other->startLine());
        $startColumn = $this->startLine < $other->startLine()
            ? $this->startColumn
            : ($this->startLine > $other->startLine()
                ? $other->startColumn()
                : min($this->startColumn, $other->startColumn()));

        // Find latest end
        $endLine = max($this->endLine, $other->endLine());
        $endColumn = $this->endLine > $other->endLine()
            ? $this->endColumn
            : ($this->endLine < $other->endLine()
                ? $other->endColumn()
                : max($this->endColumn, $other->endColumn()));

        return new self($startLine, $startColumn, $endLine, $endColumn, $this->file);
    }

    #[\Override]
    public function toString(): string
    {
        $base = $this->file !== null ? "{$this->file}:" : '';
        $base .= "{$this->startLine}:{$this->startColumn}";

        // For multi-line or long spans, show end position too
        if ($this->isMultiLine() || ($this->endColumn - $this->startColumn) >= 10) {
            $base .= "-{$this->endLine}:{$this->endColumn}";
        }

        return $base;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    #[\Override]
    public function toArray(): array
    {
        return [
            'startLine' => $this->startLine,
            'startColumn' => $this->startColumn,
            'endLine' => $this->endLine,
            'endColumn' => $this->endColumn,
            'file' => $this->file,
        ];
    }

    /**
     * Creates a position from array representation.
     *
     * Used for:
     * - Deserializing cached positions
     * - Loading positions from JSON
     * - Testing
     *
     * @param array{startLine: int, startColumn: int, endLine: int, endColumn: int, file?: string|null} $data
     *
     * @return static Reconstructed position
     *
     * @throws \InvalidArgumentException If data is invalid
     *
     * @example
     * ```php
     * $data = json_decode($json, true);
     * $position = Position::fromArray($data);
     * ```
     */
    #[\Override]
    public static function fromArray(array $data): static
    {
        if (!isset($data['startLine'], $data['startColumn'], $data['endLine'], $data['endColumn'])) {
            throw new \InvalidArgumentException('Invalid position data: missing required fields');
        }

        return new self(
            startLine: $data['startLine'],
            startColumn: $data['startColumn'],
            endLine: $data['endLine'],
            endColumn: $data['endColumn'],
            file: $data['file'] ?? null,
        );
    }

    /**
     * Creates a position for a single point (zero-width).
     *
     * Useful for:
     * - Cursor positions
     * - Insertion points
     * - Error markers
     *
     * @param int $line Line number (1-indexed)
     * @param int $column Column number (1-indexed)
     * @param string|null $file Optional file path
     *
     * @return self Zero-width position
     *
     * @example
     * ```php
     * // Cursor at line 42, column 15
     * $cursorPos = Position::point(42, 15, 'User.php');
     * ```
     */
    public static function point(int $line, int $column, ?string $file = null): self
    {
        return new self($line, $column, $line, $column, $file);
    }

    /**
     * Creates a position spanning entire lines.
     *
     * Useful for:
     * - Line-based operations
     * - Block selections
     * - Comment ranges
     *
     * Start column is 1 (first character of start line).
     * End column is large enough to cover any reasonable line length.
     *
     * @param int $startLine Starting line (1-indexed)
     * @param int $endLine Ending line (1-indexed)
     * @param string|null $file Optional file path
     *
     * @return self Position spanning entire lines
     *
     * @example
     * ```php
     * // Select lines 10-20 entirely
     * $range = Position::lines(10, 20, 'User.php');
     * ```
     */
    public static function lines(int $startLine, int $endLine, ?string $file = null): self
    {
        return new self($startLine, 1, $endLine, PHP_INT_MAX, $file);
    }

    /**
     * Returns the line count spanned by this position.
     *
     * @return int Number of lines (1 for single-line positions)
     *
     * @example
     * ```php
     * $pos = new Position(10, 1, 15, 5);
     * echo $pos->lineCount(); // 6 (lines 10-15 inclusive)
     * ```
     */
    public function lineCount(): int
    {
        return $this->endLine - $this->startLine + 1;
    }

    /**
     * Returns the approximate character length.
     *
     * Note: This is approximate because we don't have the actual source text.
     * For single-line positions, it's accurate.
     * For multi-line positions, it's an estimate.
     *
     * @return int Approximate character count
     *
     * @example
     * ```php
     * $pos = new Position(10, 5, 10, 14);
     * echo $pos->length(); // 10 (columns 5-14 inclusive)
     * ```
     */
    public function length(): int
    {
        if ($this->isMultiLine()) {
            // Multi-line: can't calculate accurately without source text
            return -1; // Return -1 to indicate "unknown"
        }

        return $this->endColumn - $this->startColumn + 1;
    }

    /**
     * Shifts position by given line and column offsets.
     *
     * Useful for:
     * - Moving positions after insertions
     * - Template expansion
     * - Code generation
     *
     * @param int $lineOffset Lines to shift (can be negative)
     * @param int $columnOffset Columns to shift (can be negative)
     *
     * @return self New shifted position
     *
     * @example
     * ```php
     * $pos = new Position(10, 5, 10, 14);
     * $shifted = $pos->shift(lineOffset: 5, columnOffset: 2);
     * // Result: line 15, columns 7-16
     * ```
     */
    public function shift(int $lineOffset, int $columnOffset): self
    {
        return new self(
            startLine: max(1, $this->startLine + $lineOffset),
            startColumn: max(1, $this->startColumn + $columnOffset),
            endLine: max(1, $this->endLine + $lineOffset),
            endColumn: max(1, $this->endColumn + $columnOffset),
            file: $this->file,
        );
    }
}
