<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\Span;

/**
 * Conservative index of unconditional, same-file named classes.
 *
 * Preconditions: index all sections before resolving calls.
 * Thread-safety: local to one semantic pass.
 * Side effects: stores declaration metadata; never loads PHP classes.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NoDiscardMethodIndex;
 * use KaririCode\Parser\Core\Semantic\NoDiscardScope;
 *
 * $source = '<?php class Stock { #[\NoDiscard] public static function reserve(): bool'
 *     . ' { return true; } }';
 * $class = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $index = new NoDiscardMethodIndex();
 * $index->register($class, new NoDiscardScope('App'), budget: null);
 *
 * assert($index->requiresResult('app\stock', 'reserve', static: true));
 * assert(!$index->requiresResult('app\stock', 'release', static: true));
 * ```
 *
 * References: PHP method inheritance and visibility; RFC NoDiscard.
 *
 * @experimental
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
        $entry = [
            'parent' => $parent instanceof Expr\NameNode ? $scope->attributeName($parent->name()) : null,
            'traits' => false,
            'abstract' => $node->isAbstract(),
            'methods' => [],
        ];

        foreach ($node->members() as $member) {
            $budget?->checkpoint($member->span());
            if ($member instanceof Decl\TraitUseNode) {
                $entry['traits'] = true;
            } elseif ($member instanceof Decl\MethodNode) {
                $key = strtolower($member->name());
                $entry['methods'][$key] = self::methodEntry(method: $member, scope: $scope, duplicate: isset($entry['methods'][$key]));
            }
        }

        $this->classes[$name] = $entry;
    }

    /** @return array{static: bool, eligible: bool} */
    private static function methodEntry(Decl\MethodNode $method, NoDiscardScope $scope, bool $duplicate): array
    {
        $eligible = !$duplicate
            && $method->visibility() === Visibility::Public
            && !$method->isAbstract()
            && NoDiscardRules::hasAttribute(node: $method, name: 'nodiscard', scope: $scope)
            && NoDiscardRules::violation(node: $method, scope: $scope) === null;

        return ['static' => $method->isStatic(), 'eligible' => $eligible];
    }

    public function requiresResult(string $class, string $method, bool $static, ?ResourceBudget $budget = null): bool
    {
        if (!$static && ($this->classes[$class]['abstract'] ?? false)) {
            return false;
        }

        $candidate = $this->findMethod(class: $class, method: strtolower($method), budget: $budget);

        return $candidate !== null && $candidate['eligible'] && $candidate['static'] === $static;
    }

    /** @return array{static: bool, eligible: bool}|null */
    private function findMethod(string $class, string $method, ?ResourceBudget $budget): ?array
    {
        $seen = [];

        while ($class !== '') {
            $budget?->checkpoint(Span::zero());
            $entry = $this->classes[$class] ?? null;

            if ($entry === null || isset($seen[$class])) {
                return null;
            }

            $seen[$class] = true;
            $candidate = $entry['methods'][$method] ?? null;

            if ($candidate !== null || $entry['traits']) {
                return $candidate;
            }

            $class = $entry['parent'] ?? '';
        }

        return null;
    }
}
