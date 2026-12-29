<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Lexical names and enclosing named declaration identities.
 *
 * Preconditions: a called class is exact only when proved independently.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\LexicalNameContext;
 * use KaririCode\Parser\Core\Semantic\LexicalScope;
 *
 * $scope = new LexicalScope(
 *     names: new LexicalNameContext('App'),
 *     class: 'app\service',
 *     callable: 'app\service::run',
 * );
 *
 * $dispatch = $scope->dispatch();
 *
 * assert($dispatch->scope === 'app\service');
 * assert($dispatch->calledClass === null);   // the late static class is not known
 * ```
 *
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
