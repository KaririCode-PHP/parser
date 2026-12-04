<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Selects the target-language feature set, including the experimental PHP 8.6 target.
 *
 * Preconditions: select independently of the host runtime; PHP 8.6 support is partial.
 * Thread-safety: immutable enum.
 * Side effects: none.
 * Example: PhpVersion::Php84.
 * References: PHP 8.5 migration guide; ARFA 1.3.
 *
 * @api
 */
enum PhpVersion
{
    case Php84;
    case Php85;
    case Php86;
}
