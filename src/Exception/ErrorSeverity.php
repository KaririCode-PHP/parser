<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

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
