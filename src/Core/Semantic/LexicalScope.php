<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Lexical names and enclosing named declaration identities.
 *
 * Preconditions: a called class is exact only when proved independently.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: method scope App\Service with unknown late-static class.
 * References: PHP lexical visibility and late static binding.
 *
 * @experimental
 */
final readonly class LexicalScope
{
    public function __construct(
        public LexicalNameContext $names,
        public ?string $class = null,
        public ?string $callable = null,
        public ?string $calledClass = null,
    ) {}

    public function dispatch(): MethodDispatchContext
    {
        return new MethodDispatchContext(names: $this->names->nominal(), scope: $this->class, calledClass: $this->calledClass);
    }
}
