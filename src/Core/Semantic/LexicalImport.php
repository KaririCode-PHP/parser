<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Expanded lexical import with original target spelling.
 *
 * Preconditions: both strings are nonempty.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: alias P for Vendor\Package.
 * References: PHP namespace import rules.
 *
 * @experimental
 */
final readonly class LexicalImport
{
    public function __construct(public string $alias, public string $name) {}
}
