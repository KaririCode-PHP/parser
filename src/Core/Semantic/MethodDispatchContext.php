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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\MethodDispatchContext;
 * use KaririCode\Parser\Core\Semantic\NominalNameContext;
 *
 * // static:: inside Base, called on the subclass Invoice
 * $context = new MethodDispatchContext(
 *     names: new NominalNameContext('App'),
 *     scope: 'app\base',
 *     calledClass: 'app\invoice',
 * );
 *
 * assert($context->names->resolve('Invoice') === $context->calledClass);
 * assert((new MethodDispatchContext())->scope === null);
 * ```
 *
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
