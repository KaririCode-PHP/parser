<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use InvalidArgumentException;

/**
 * Represents a position in source code with line/column information.
 *
 * Position tracking is fundamental to parser quality, enabling:
 * - Precise error reporting: "Syntax error at line 42, column 15"
 * - IDE integration: Jump-to-definition, hover tooltips, diagnostics
 * - Code formatters: Preserve whitespace and original formatting
 * - Diff tools: Compare ASTs across versions with source mapping
 * - Debugging: Map AST nodes back to source for analysis
 *
 * Design Decisions:
 * - Immutable: Once created, positions never change
 * - 1-indexed: Lines and columns start at 1 (human-friendly)
 * - Inclusive: End positions include the last character
 * - Optional file: Supports multi-file parsing contexts
 *
 * Memory Profile:
 * - ~80 bytes per position (4 integers + 1 string reference + object overhead)
 * - Shared file paths reduce memory (string interning)
 * - Acceptable trade-off for debugging power
 *
 * @example Creating Positions
 * ```php
 * // Single-line token: $user
 * $pos = new Position(
 *     startLine: 10,
 *     startColumn: 5,
 *     endLine: 10,
 *     endColumn: 10,
 *     file: 'User.php'
 * );
 *
 * // Multi-line block: function definition
 * $pos = new Position(
 *     startLine: 20,
 *     startColumn: 1,
 *     endLine: 35,
 *     endColumn: 5,
 *     file: 'UserRepository.php'
 * );
 * ```
 *
 * @example Error Reporting
 * ```php
 * throw new ParsingError(
 *     message: "Unexpected token",
 *     position: $token->position(),
 * );
 * // Output: "Unexpected token at User.php:42:15"
 * ```
 * @package KaririCode\Parser\Contract
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
interface Position
{
    /**
     * Returns the starting line number (1-indexed).
     *
     * Line numbers follow standard text editor conventions:
     * - First line is 1 (not 0)
     * - Line breaks increment the counter
     * - Empty files start at line 1
     *
     * @return int Line number starting from 1
     *
     * @example
     * ```php
     * $pos = new Position(42, 15, 42, 20);
     * echo $pos->startLine(); // 42
     * ```
     */
    public function startLine(): int;

    /**
     * Returns the starting column number (1-indexed).
     *
     * Column numbers represent character offsets:
     * - First character is column 1 (not 0)
     * - Tabs count as single characters (use tab width for display)
     * - Unicode characters count as 1 column (use grapheme clusters for display)
     *
     * @return int Column number starting from 1
     *
     * @example
     * ```php
     * $pos = new Position(42, 15, 42, 20);
     * echo $pos->startColumn(); // 15
     * ```
     */
    public function startColumn(): int;

    /**
     * Returns the ending line number (1-indexed, inclusive).
     *
     * For multi-line constructs, this differs from startLine().
     * For single-line tokens, this equals startLine().
     *
     * @return int Line number starting from 1
     *
     * @example Single-line
     * ```php
     * $pos = new Position(42, 15, 42, 20);
     * echo $pos->endLine(); // 42 (same as startLine)
     * ```
     *
     * @example Multi-line
     * ```php
     * $pos = new Position(10, 1, 25, 5);
     * echo $pos->endLine(); // 25 (function body)
     * ```
     */
    public function endLine(): int;

    /**
     * Returns the ending column number (1-indexed, inclusive).
     *
     * The end column points to the LAST character of the construct,
     * not the character after it (inclusive, not exclusive).
     *
     * @return int Column number starting from 1
     *
     * @example
     * ```php
     * // Token: $user (5 characters)
     * $pos = new Position(42, 10, 42, 14); // Columns 10-14 inclusive
     * echo $pos->endColumn(); // 14
     * ```
     */
    public function endColumn(): int;

    /**
     * Returns the file path this position refers to, or null if not applicable.
     *
     * File paths enable:
     * - Multi-file parsing: Track which file each node came from
     * - Error reporting: Show file context in diagnostics
     * - IDE integration: Jump to file location
     *
     * Path Format:
     * - Use absolute paths for consistency
     * - Normalize separators (/ on Unix, \ on Windows)
     * - Store as string (not SplFileInfo) for serialization
     *
     * @return string|null Absolute or relative file path, or null
     *
     * @example
     * ```php
     * $pos = new Position(42, 15, 42, 20, '/path/to/User.php');
     * echo $pos->file(); // '/path/to/User.php'
     * ```
     */
    public function file(): ?string;

    /**
     * Checks if this position spans multiple lines.
     *
     * Useful for:
     * - Formatting decisions: Single-line vs block formatting
     * - Error messages: "Multi-line construct incomplete"
     * - Code metrics: Count multiline vs single-line constructs
     *
     * @return bool True if endLine > startLine
     *
     * @example
     * ```php
     * $singleLine = new Position(10, 5, 10, 15);
     * var_dump($singleLine->isMultiLine()); // false
     *
     * $multiLine = new Position(10, 5, 15, 10);
     * var_dump($multiLine->isMultiLine()); // true
     * ```
     */
    public function isMultiLine(): bool;

    /**
     * Checks if this position contains another position entirely.
     *
     * Position A contains position B if:
     * - A.startLine < B.startLine OR (A.startLine == B.startLine AND A.startColumn <= B.startColumn)
     * - A.endLine > B.endLine OR (A.endLine == B.endLine AND A.endColumn >= B.endColumn)
     * - Both positions are in the same file (or both have no file)
     *
     * Use cases:
     * - Scope analysis: "Is variable X declared in function Y's scope?"
     * - Code folding: Determine foldable regions
     * - Selection tools: "Does this class contain the cursor position?"
     *
     * @param Position $other Position to check
     *
     * @return bool True if this position contains the other
     *
     * @example
     * ```php
     * $function = new Position(10, 1, 50, 5); // Function definition
     * $variable = new Position(25, 10, 25, 15); // Variable inside function
     *
     * var_dump($function->contains($variable)); // true
     * var_dump($variable->contains($function)); // false
     * ```
     */
    public function contains(self $other): bool;

    /**
     * Checks if this position overlaps with another position.
     *
     * Positions overlap if they share any source code range, even partially.
     * Overlapping includes:
     * - Complete containment: A contains B
     * - Partial overlap: A and B intersect
     * - Touching boundaries: A.end == B.start (configurable)
     *
     * Use cases:
     * - Conflict detection: "Do two refactorings overlap?"
     * - Diagnostic filtering: "Show only non-overlapping errors"
     * - Code coverage: "Which lines are covered by tests?"
     *
     * @param Position $other Position to check
     *
     * @return bool True if positions overlap
     *
     * @example
     * ```php
     * $posA = new Position(10, 5, 15, 10);
     * $posB = new Position(12, 1, 20, 5);
     *
     * var_dump($posA->overlaps($posB)); // true (lines 12-15 overlap)
     * ```
     */
    public function overlaps(self $other): bool;

    /**
     * Merges this position with another to create a spanning position.
     *
     * The merged position spans from the earliest start to the latest end
     * of both positions. Useful for:
     * - Combining tokens: Merge 'public' + 'function' into 'public function'
     * - Error ranges: Show entire problematic region
     * - Selection expansion: Extend selection to cover both nodes
     *
     * Requirements:
     * - Both positions must be in the same file
     * - Returns a new Position (immutable)
     *
     * @param Position $other Position to merge with
     *
     * @return static New position spanning both ranges
     *
     * @throws InvalidArgumentException If files differ
     *
     * @example
     * ```php
     * $public = new Position(10, 1, 10, 6);   // 'public'
     * $function = new Position(10, 8, 10, 15); // 'function'
     *
     * $merged = $public->merge($function);
     * // Result: Position(10, 1, 10, 15) - 'public function'
     * ```
     */
    public function merge(self $other): static;

    /**
     * Creates a Position object from an array representation.
     *
     * This is the inverse of toArray() and is useful for deserializing
     * positions from JSON, cache, or other storage formats.
     *
     * @param array{startLine: int, startColumn: int, endLine: int, endColumn: int, file: string|null} $data
     *
     * @return static Reconstructed Position object
     *
     * @throws InvalidArgumentException If required fields are missing or invalid
     *
     * @example
     * ```php
     * $data = ['startLine' => 10, 'startColumn' => 5, 'endLine' => 10, 'endColumn' => 10, 'file' => 'User.php'];
     * $pos = Position::fromArray($data);
     * ```
     */
    public static function fromArray(array $data): static;

    /**
     * Returns a human-readable string representation.
     *
     * Format: "file:line:column" or "line:column" if no file
     *
     * Examples:
     * - "User.php:42:15"
     * - "42:15" (no file)
     * - "User.php:10:1-25:5" (multi-line, optional)
     *
     * @return string Human-readable position
     *
     * @example
     * ```php
     * $pos = new Position(42, 15, 42, 20, 'User.php');
     * echo $pos->toString(); // "User.php:42:15"
     * echo (string) $pos;    // "User.php:42:15" (via __toString)
     * ```
     */
    public function toString(): string;

    /**
     * Serializes position to array for JSON/cache.
     *
     * Array structure:
     * ```php
     * [
     *     'startLine' => 42,
     *     'startColumn' => 15,
     *     'endLine' => 42,
     *     'endColumn' => 20,
     *     'file' => 'User.php',
     * ]
     * ```
     *
     * @return array{startLine: int, startColumn: int, endLine: int, endColumn: int, file: string|null}
     *
     * @example
     * ```php
     * $json = json_encode($position->toArray());
     * ```
     */
    public function toArray(): array;
}
