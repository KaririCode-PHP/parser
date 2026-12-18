<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Lexical scope and optional exact called class for method dispatch.
 *
 * Preconditions: scope and called class, when supplied, are canonical names
 * certified by the caller; the name context belongs to the call site.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a forwarding static call inside a known class.
 * References: PHP method visibility and late static binding.
 *
 * @experimental
 */
final readonly class MethodDispatchContext
{
    public function __construct(
        public NominalNameContext $names = new NominalNameContext(),
        public ?string $scope = null,
        public ?string $calledClass = null,
    ) {}
}
