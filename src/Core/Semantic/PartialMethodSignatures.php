<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Resolves explicit class targets and fresh named instances, without loading classes.
 * Preconditions: all unconditional class declarations registered before lookup.
 * Thread-safety: per-pass instance.
 * Side effects: stores local declaration metadata and checks resource budget.
 * Example: resolve($partial, $scope, $budget).
 * References: PHP 8.6 partial application and method inheritance.
 *
 * @internal
 */
final class PartialMethodSignatures
{
    /** @var array<string, array{owner: Decl\ClassNode, name: string, parent: string, traits: bool, methods: array<string, Decl\MethodNode|null>}|null> */
    private array $classes = [];

    public function register(Decl\ClassNode $class, NoDiscardScope $scope, ?ResourceBudget $budget): void
    {
        if ($class->isAnonymous()) {
            return;
        }
        $key = $scope->declaredFunction($class->name());
        $this->classes[$key] = array_key_exists($key, $this->classes) ? null : self::indexClass(owner: $class, scope: $scope, budget: $budget);
    }

    /** @return array{string, Decl\MethodNode}|null */
    public function resolve(Expr\PartialApplicationNode $node, NoDiscardScope $scope, ?ResourceBudget $budget): ?array
    {
        $member = $node->member();
        if ($member === null || $node->nameExpression() !== null) {
            return null;
        }
        $target = $node->target();
        if (!$node->isStatic() && $target instanceof Expr\NewNode) {
            $target = $target->class_();
        } elseif (!$node->isStatic()) {
            return null;
        }
        if (!$target instanceof Expr\NameNode || $target->attribute('parenthesized') === true) {
            return null;
        }

        // self, parent and static find no class: the parser builds no class or import of those names.
        return $this->find(class: $scope->attributeName($target->name()), member: strtolower($member), static: $node->isStatic(), budget: $budget);
    }

    /** @return array{string, Decl\MethodNode}|null */
    private function find(string $class, string $member, bool $static, ?ResourceBudget $budget): ?array
    {
        $seen = [];
        while ($class !== '') {
            if (count($seen) >= 256 || isset($seen[$class]) || !isset($this->classes[$class])) {
                return null;
            }
            $seen[$class] = true;
            $entry = $this->classes[$class];
            $budget?->checkpoint($entry['owner']->span());
            if (array_key_exists($member, $entry['methods'])) {
                $method = $entry['methods'][$member];

                return $method !== null && self::eligible($method, $static) ? [$entry['name'] . '::' . $method->name(), $method] : null;
            }
            if ($entry['traits']) {
                return null;
            }
            $class = $entry['parent'];
        }

        return null;
    }

    /** @return array{owner: Decl\ClassNode, name: string, parent: string, traits: bool, methods: array<string, Decl\MethodNode|null>} */
    private static function indexClass(Decl\ClassNode $owner, NoDiscardScope $scope, ?ResourceBudget $budget): array
    {
        $parent = $owner->extends_();
        $entry = [
            'owner' => $owner,
            'name' => $scope->declaredName($owner->name()),
            'parent' => $parent instanceof Expr\NameNode ? $scope->attributeName($parent->name()) : '',
            'traits' => false,
            'methods' => [],
        ];
        foreach ($owner->members() as $item) {
            $budget?->checkpoint($item->span());
            if ($item instanceof Decl\TraitUseNode) {
                $entry['traits'] = true;
            } elseif ($item instanceof Decl\MethodNode) {
                $name = strtolower($item->name());
                $entry['methods'][$name] = array_key_exists($name, $entry['methods']) ? null : $item;
            }
        }

        return $entry;
    }

    private static function eligible(Decl\MethodNode $method, bool $static): bool
    {
        return $method->visibility() === Visibility::Public && !$method->isAbstract() && $method->isStatic() === $static;
    }
}
