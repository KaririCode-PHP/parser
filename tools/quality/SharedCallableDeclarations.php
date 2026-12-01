<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\UseGroupNode;

/** Research-only shared declaration registration. Does not merge eligibility
 * policies, ancestry or resolution outcomes. Never used with ResourceBudget.
 * Every namespace gets its own mutable scope, consumed in source order.
 */
final class SharedCallableDeclarations
{
    /** @var array<string, Decl\FunctionNode|null> */
    public array $functions = [];

    public readonly PartialMethodSignatures $methods;
    public readonly NoDiscardIndex $noDiscard;

    private function __construct()
    {
        $this->methods = new PartialMethodSignatures();
        $this->noDiscard = new NoDiscardIndex();
    }

    public static function build(Node $ast): self
    {
        $index = new self();
        $scope = new NoDiscardScope('');
        foreach ($ast->children() as $node) {
            if (!$node instanceof Decl\NamespaceNode) {
                $index->register($node, $scope);
                continue;
            }
            $scope = new NoDiscardScope($node->name() ?? '');
            if ($node->attribute('bracedNamespace') === true || $node->statements() !== []) {
                foreach ($node->statements() as $statement) {
                    $index->register($statement, $scope);
                }
                $scope = new NoDiscardScope('');
            }
        }

        return $index;
    }

    private function register(Node $node, NoDiscardScope $scope): void
    {
        if ($node instanceof Decl\UseNode) {
            $scope->import($node);
        } elseif ($node instanceof UseGroupNode) {
            foreach ($node->uses() as $use) {
                $scope->import($use);
            }
        } elseif ($node instanceof Decl\FunctionNode) {
            $name = $scope->declaredFunction($node->name());
            $this->functions[$name] = array_key_exists($name, $this->functions) ? null : $node;
            $this->noDiscard->registerFunction($node, $scope);
        } elseif ($node instanceof Decl\ClassNode) {
            $this->methods->register(class: $node, scope: $scope, budget: null);
            $this->noDiscard->methods->register(node: $node, scope: $scope, budget: null);
        }
    }
}
