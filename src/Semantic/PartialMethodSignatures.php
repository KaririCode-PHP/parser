<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Resolves explicit class targets and fresh named instances, without loading classes.
 * Preconditions: all unconditional class declarations registered before lookup.
 * Thread-safety: per-pass instance.
 * Side effects: stores local declaration metadata and checks resource budget.
 * Example: resolve($partial, $scope, $budget).
 * References: PHP 8.6 partial application and method inheritance.
 */
final class PartialMethodSignatures
{
    /** @var array<string, array{Decl\ClassNode, NoDiscardScope}|null> */
    private array $classes = [];

    public function register(Decl\ClassNode $class, NoDiscardScope $scope): void
    {
        if ($class->isAnonymous()) {
            return;
        }
        $key = $scope->declaredFunction($class->name());
        $this->classes[$key] = array_key_exists($key, $this->classes) ? null : [$class, clone $scope];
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
        if (!$target instanceof Expr\NameNode) {
            return null;
        }

        $name = strtolower($target->name());
        if (in_array(needle: $name, haystack: ['self', 'parent', 'static'], strict: true)) {
            return null;
        }

        return $this->find(class: $scope->attributeName($name), member: strtolower($member), static: $node->isStatic(), budget: $budget);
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
            [$owner, $scope] = $this->classes[$class];
            $budget?->checkpoint($owner->span());
            [$method, $blocked] = self::localMethod(owner: $owner, member: $member, budget: $budget);
            if ($method !== null) {
                return self::eligible($method, $static) ? [$class . '::' . $member, $method] : null;
            }
            if ($blocked) {
                return null;
            }
            $parent = $owner->extends_();
            $class = $parent instanceof Expr\NameNode ? $scope->attributeName($parent->name()) : '';
        }

        return null;
    }

    /** @return array{?Decl\MethodNode, bool} */
    private static function localMethod(Decl\ClassNode $owner, string $member, ?ResourceBudget $budget): array
    {
        $found = null;
        $blocked = false;
        foreach ($owner->members() as $item) {
            $budget?->checkpoint($item->span());
            if ($item instanceof Decl\TraitUseNode) {
                $blocked = true;
            } elseif ($item instanceof Decl\MethodNode && strtolower($item->name()) === $member) {
                if ($found !== null) {
                    return [null, true];
                }
                $found = $item;
            }
        }

        return [$found, $blocked];
    }

    private static function eligible(Decl\MethodNode $method, bool $static): bool
    {
        return $method->visibility() === Visibility::Public && !$method->isAbstract() && $method->isStatic() === $static;
    }
}
