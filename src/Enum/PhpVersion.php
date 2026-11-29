<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Selects the supported target-language feature set.
 *
 * Preconditions: select PHP 8.4 or 8.5 independently of the host runtime.
 * Thread-safety: immutable enum.
 * Side effects: none.
 * Example: PhpVersion::Php84.
 * References: PHP 8.5 migration guide; ARFA 1.3.
 */
enum PhpVersion
{
    case Php84;
    case Php85;
}
