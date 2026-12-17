<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;

/**
 * Same-file declaration index for one NoDiscard pass.
 *
 * Preconditions: declarations are registered before calls are inspected.
 * Thread-safety: mutable, local to a single pass.
 * Side effects: records declarations, never loads user code.
 * Example: $index = new NoDiscardIndex().
 * References: RFC marking_return_value_as_important.
 *
 * @experimental
 */
final class NoDiscardIndex
{
    /** @var array<string, bool> */
    private array $functions = [];

    public function __construct(
        public readonly NoDiscardMethodIndex $methods = new NoDiscardMethodIndex(),
    ) {}

    public function registerFunction(FunctionNode $node, NoDiscardScope $scope): void
    {
        $name = $scope->declaredFunction($node->name());
        $this->functions[$name] = !isset($this->functions[$name])
            && NoDiscardRules::hasAttribute(node: $node, name: 'nodiscard', scope: $scope)
            && NoDiscardRules::violation(node: $node, scope: $scope) === null;
    }

    public function requiresFunctionResult(string $name): bool
    {
        return $this->functions[$name] ?? false;
    }
}
