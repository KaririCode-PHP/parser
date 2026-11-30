<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Conservative index of unconditional, same-file named classes.
 *
 * Preconditions: index all sections before resolving calls.
 * Thread-safety: local to one semantic pass.
 * Side effects: stores declaration metadata; never loads PHP classes.
 * Example: $index->requiresResult('app\service', 'run', true).
 * References: PHP method inheritance and visibility; RFC NoDiscard.
 */
final class NoDiscardMethodIndex
{
    /** @var array<string, array{parent: ?string, traits: bool, abstract: bool, methods: array<string, array{static: bool, eligible: bool}>}|null> */
    private array $classes = [];

    public function register(Decl\ClassNode $node, NoDiscardScope $scope, ?ResourceBudget $budget): void
    {
        if ($node->isAnonymous()) {
            return;
        }

        $name = $scope->declaredFunction($node->name());

        if (array_key_exists($name, $this->classes)) {
            $this->classes[$name] = null;

            return;
        }

        $parent = $node->extends_();
        $this->classes[$name] = [
            'parent' => $parent instanceof Expr\NameNode ? $scope->attributeName($parent->name()) : null,
            'traits' => false,
            'abstract' => $node->isAbstract(),
            'methods' => [],
        ];

        foreach ($node->members() as $member) {
            $budget?->checkpoint($member->span());
            if ($member instanceof Decl\TraitUseNode) {
                $this->classes[$name]['traits'] = true;
            } elseif ($member instanceof Decl\MethodNode) {
                $this->registerMethod(class: $name, method: $member, scope: $scope);
            }
        }
    }

    private function registerMethod(string $class, Decl\MethodNode $method, NoDiscardScope $scope): void
    {
        $name = strtolower($method->name());
        $entry = $this->classes[$class] ?? null;

        if ($entry === null) {
            return;
        }

        $eligible = !isset($entry['methods'][$name])
            && $method->visibility() === Visibility::Public
            && !$method->isAbstract()
            && NoDiscardRules::hasAttribute(node: $method, name: 'nodiscard', scope: $scope)
            && NoDiscardRules::violation(node: $method, scope: $scope) === null;

        $entry['methods'][$name] = ['static' => $method->isStatic(), 'eligible' => $eligible];
        $this->classes[$class] = $entry;
    }

    public function requiresResult(string $class, string $method, bool $static, ?ResourceBudget $budget = null): bool
    {
        $method = strtolower($method);
        $seen = [];
        $first = true;

        while ($class !== '') {
            $budget?->checkpoint();
            $entry = $this->classes[$class] ?? null;

            if ($entry === null || isset($seen[$class]) || ($first && !$static && $entry['abstract'])) {
                return false;
            }

            $seen[$class] = true;
            $candidate = $entry['methods'][$method] ?? null;

            if ($candidate !== null) {
                return $candidate['eligible'] && $candidate['static'] === $static;
            }

            if ($entry['traits']) {
                return false;
            }

            $first = false;
            $class = $entry['parent'] ?? '';
        }

        return false;
    }
}
