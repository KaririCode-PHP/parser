<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\MethodNode;

/**
 * A selected method body and its exact called class, if known.
 *
 * Preconditions: the declaration is concrete and accessible at the call site.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: an inherited method on a concrete subclass.
 * References: PHP method dispatch and late static binding.
 *
 * @experimental
 */
final readonly class ResolvedMethod
{
    public function __construct(
        public string $owner,
        public MethodNode $declaration,
        public ?string $calledClass,
    ) {}

    public function key(): string
    {
        return $this->owner . '::' . strtolower($this->declaration->name());
    }
}
