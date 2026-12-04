<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// Literal family of an interpolated string: "…", heredoc, or `…`.

/**
 * The literal an interpolated string came from: double quotes, a heredoc or backticks.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $shell = $node->interpolationKind() === InterpolationKind::ShellExec;
 *
 * References: ADR-001 (string interpolation). ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum InterpolationKind
{
    case DoubleQuoted;
    case Heredoc;
    case ShellExec;
}
