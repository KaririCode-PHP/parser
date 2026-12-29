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
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\InterpolationKind;
 *
 * $node = (new PhpParser())->parse('<?php `ls $dir`;')->ast?->children()[0]->children()[0];
 * assert($node instanceof InterpolatedStringNode);
 *
 * assert($node->interpolationKind() === InterpolationKind::ShellExec);
 * ```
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
