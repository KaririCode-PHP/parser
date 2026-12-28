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
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\PropertyNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\Visibility;
 *
 * $source = '<?php class Order { public private(set) int $total; }';
 * $property = (new PhpParser())->parse($source)->ast?->children()[0]->children()[0];
 * assert($property instanceof PropertyNode);
 *
 * assert($property->visibility() === Visibility::Public);
 * assert($property->writeVisibility() === Visibility::Private);
 * ```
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
