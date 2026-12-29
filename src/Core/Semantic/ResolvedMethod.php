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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\MethodNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ResolvedMethod;
 *
 * $method = (new PhpParser())->parse('<?php class Base { function Total() {} }')
 *     ->ast?->children()[0]->children()[0];
 * assert($method instanceof MethodNode);
 *
 * $resolved = new ResolvedMethod(owner: 'base', declaration: $method, calledClass: 'invoice');
 *
 * assert($resolved->key() === 'base::total');
 * ```
 *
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
