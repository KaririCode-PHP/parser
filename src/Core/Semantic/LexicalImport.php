<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Expanded lexical import with original target spelling.
 *
 * Preconditions: both strings are nonempty.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\LexicalImport;
 *
 * $import = new LexicalImport(alias: 'Money', name: 'Vendor\Billing\Money');
 *
 * assert($import->alias === 'Money');
 * assert($import->name === 'Vendor\Billing\Money');
 * ```
 *
 * References: PHP namespace import rules.
 *
 * @experimental
 */
final readonly class LexicalImport
{
    public function __construct(public string $alias, public string $name) {}
}
