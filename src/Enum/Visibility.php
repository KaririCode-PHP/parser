<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * The visibility of a member, read or, for asymmetric visibility, write.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $privateSet = $property->writeVisibility() === Visibility::Private;
 *
 * References: ADR-003. ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum Visibility
{
    case Public;
    case Protected;
    case Private;
}
