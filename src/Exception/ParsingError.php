<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Parser\Contract\Position;

/**
 * Exception for parsing errors with position tracking and severity levels.
 *
 * ParsingError provides rich error information for:
 * - Syntax errors: Invalid token sequences
 * - Semantic errors: Type mismatches, undefined references
 * - Warnings: Deprecated syntax, suspicious code
 * - Info: Style suggestions, optimization hints
 *
 * Design Features:
 * - Position tracking: Exact error location
 * - Severity levels: Error, Warning, Info
 * - Error codes: Programmatic error identification
 * - Context: Surrounding code for better diagnostics
 * - Suggestions: Potential fixes
 *
 * KaririCode\Parser's Error Recovery:
 * - Non-fatal: Parsing continues despite errors (when recovery enabled)
 * - Collected: All errors gathered in one pass
 * - Actionable: Each error includes fix suggestions
 *
 * @example Basic Syntax Error
 * ```php
 * throw new ParsingError(
 *     message: "Unexpected token '}'",
 *     position: new Position(42, 15, 42, 15, 'User.php'),
 *     severity: ErrorSeverity::ERROR,
 *     code: 'E001'
 * );
 * // Output: "[ERROR E001] Unexpected token '}' at User.php:42:15"
 * ```
 *
 * @example Error with Suggestions
 * ```php
 * throw new ParsingError(
 *     message: "Missing semicolon after statement",
 *     position: $position,
 *     severity: ErrorSeverity::ERROR,
 *     suggestions: [
 *         "Add ';' at the end of line 42",
 *         "Check if statement is complete",
 *     ]
 * );
 * ```
 *
 * @package KaririCode\Parser\Exception
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
class ParsingError extends \Exception
{
    /**
     * Error severity level.
     */
    private readonly ErrorSeverity $severity;

    /**
     * Context lines around the error (for display).
     *
     * @var array<int, string>
     */
    private readonly array $context;

    /**
     * Suggested fixes for this error.
     *
     * @var array<string>
     */
    private readonly array $suggestions;

    /**
     * Creates a new parsing error.
     *
     * @param string $message Human-readable error message
     * @param Position $position Error location in source
     * @param ErrorSeverity $severity Error severity (default: ERROR)
     * @param string $code Error code (default: 'PARSE_ERROR')
     * @param array<int, string> $context Context lines around error
     * @param array<string> $suggestions Suggested fixes
     * @param \Throwable|null $previous Previous exception in chain
     */
    public function __construct(
        string $message,
        private readonly Position $position,
        ErrorSeverity $severity = ErrorSeverity::ERROR,
        readonly string $code = 'PARSE_ERROR',
        array $context = [],
        array $suggestions = [],
        ?\Throwable $previous = null,
    ) {
        $this->severity = $severity;
        $this->code = $code;
        $this->context = $context;
        $this->suggestions = $suggestions;

        // Build formatted message
        $formattedMessage = $this->formatMessage($message);

        parent::__construct($formattedMessage, 0, $previous);
    }

    /**
     * Formats the error message with position and severity.
     *
     * @param string $message Base message
     *
     * @return string Formatted message
     */
    private function formatMessage(string $message): string
    {
        return sprintf(
            '[%s %s] %s at %s',
            $this->severity->value,
            $this->code,
            $message,
            $this->position->toString()
        );
    }

    /**
     * Returns the error position.
     *
     * @return Position Error location
     */
    public function position(): Position
    {
        return $this->position;
    }

    /**
     * Returns the error severity.
     *
     * @return ErrorSeverity Severity level
     */
    public function severity(): ErrorSeverity
    {
        return $this->severity;
    }

    /**
     * Returns the error code.
     *
     * @return string Error code
     */
    public function code(): string
    {
        return $this->code;
    }

    /**
     * Returns context lines around the error.
     *
     * @return array<int, string> Map of line number => line text
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * Returns suggested fixes.
     *
     * @return array<string> List of suggestions
     */
    public function suggestions(): array
    {
        return $this->suggestions;
    }

    /**
     * Checks if this is a fatal error.
     *
     * @return bool True if severity is ERROR
     */
    public function isFatal(): bool
    {
        return $this->severity === ErrorSeverity::ERROR;
    }

    /**
     * Checks if this is a warning.
     *
     * @return bool True if severity is WARNING
     */
    public function isWarning(): bool
    {
        return $this->severity === ErrorSeverity::WARNING;
    }

    /**
     * Checks if this is informational.
     *
     * @return bool True if severity is INFO
     */
    public function isInfo(): bool
    {
        return $this->severity === ErrorSeverity::INFO;
    }

    /**
     * Returns a detailed error report.
     *
     * Includes:
     * - Error message and position
     * - Context lines with line numbers
     * - Pointer to error location
     * - Suggestions (if any)
     *
     * @return string Formatted error report
     *
     * @example
     * ```php
     * echo $error->toDetailedString();
     * // Output:
     * // [ERROR E001] Unexpected token '}' at User.php:42:15
     * //
     * //   40 | function test() {
     * //   41 |     echo "hello"
     * // > 42 |     }
     * //      |               ^
     * //   43 | }
     * //
     * // Suggestions:
     * // - Add ';' after statement on line 41
     * ```
     */
    public function toDetailedString(): string
    {
        $output = $this->getMessage() . "\n\n";

        // Add context if available
        if (!empty($this->context)) {
            $output .= $this->formatContext();
        }

        // Add suggestions if available
        if (!empty($this->suggestions)) {
            $output .= "\nSuggestions:\n";
            foreach ($this->suggestions as $suggestion) {
                $output .= "  - {$suggestion}\n";
            }
        }

        return $output;
    }

    /**
     * Formats context lines with line numbers and error pointer.
     *
     * @return string Formatted context
     */
    private function formatContext(): string
    {
        $errorLine = $this->position->startLine();
        $errorColumn = $this->position->startColumn();

        $output = '';
        foreach ($this->context as $lineNum => $lineText) {
            $prefix = $lineNum === $errorLine ? '>' : ' ';
            $output .= sprintf("  %s %3d | %s\n", $prefix, $lineNum, $lineText);

            // Add pointer to error location
            if ($lineNum === $errorLine) {
                $spaces = str_repeat(' ', $errorColumn + 7); // 7 = "  > XXX | " length
                $output .= $spaces . "^\n";
            }
        }

        return $output;
    }

    /**
     * Serializes error to array for JSON/logging.
     *
     * @return array{
     *     message: string,
     *     position: array,
     *     severity: string,
     *     code: string,
     *     context: array<int, string>,
     *     suggestions: array<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'position' => $this->position->toArray(),
            'severity' => $this->severity->value,
            'code' => $this->code,
            'context' => $this->context,
            'suggestions' => $this->suggestions,
        ];
    }

    /**
     * Creates error from array (deserialization).
     *
     * @param array{
     *     message: string,
     *     position: array,
     *     severity?: string,
     *     code?: string,
     *     context?: array<int, string>,
     *     suggestions?: array<string>
     * } $data
     *
     * @return self Reconstructed error
     */
    public static function fromArray(array $data): self
    {
        return new self(
            message: $data['message'],
            position: Position::fromArray($data['position']),
            severity: isset($data['severity']) ? ErrorSeverity::from($data['severity']) : ErrorSeverity::ERROR,
            code: $data['code'] ?? 'PARSE_ERROR',
            context: $data['context'] ?? [],
            suggestions: $data['suggestions'] ?? [],
        );
    }
}

/**
 * Error severity levels.
 *
 * @package KaririCode\Parser\Exception
 */
enum ErrorSeverity: string
{
/**
     * Fatal error: Prevents compilation/execution.
     *
     * Examples:
     * - Syntax errors
     * - Type errors
     * - Undefined references
     */
    case ERROR = 'ERROR';

/**
     * Warning: Should be fixed but doesn't prevent execution.
     *
     * Examples:
     * - Deprecated syntax
     * - Unused variables
     * - Suspicious code patterns
     */
    case WARNING = 'WARNING';

/**
     * Informational: Style suggestions, optimizations.
     *
     * Examples:
     * - Code style violations
     * - Performance suggestions
     * - Simplification opportunities
     */
    case INFO = 'INFO';

    /**
     * Returns severity as integer for sorting.
     *
     * ERROR (3) > WARNING (2) > INFO (1)
     *
     * @return int Severity level
     */
    public function level(): int
    {
        return match ($this) {
            self::ERROR => 3,
            self::WARNING => 2,
            self::INFO => 1,
        };
    }

    /**
     * Checks if this severity is more serious than another.
     *
     * @param self $other Other severity
     *
     * @return bool True if this is more serious
     */
    public function isMoreSeriousThan(self $other): bool
    {
        return $this->level() > $other->level();
    }
}
