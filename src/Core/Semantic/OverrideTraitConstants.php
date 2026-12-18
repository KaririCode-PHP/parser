<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Resolves only closed, uniquely identified same-file trait compositions.
 * Preconditions: index marks conditional and duplicate definitions unknown.
 * Thread-safety: stateless; traversal state is local.
 * Side effects: cooperative resource checkpoints.
 * Example: collect(owner: $class, scope: $scope, index: $index, budget: $budget).
 * References: PHP 8.6 Override constant composition, Zend differential fixtures.
 *
 * @internal
 */
final class OverrideTraitConstants
{
    /**
     * @param array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null> $index
     * @return array<string, array{Decl\ClassConstantNode, NoDiscardScope}|null>|null
     */
    public static function collect(Decl\ClassNode|Decl\EnumNode $owner, NoDiscardScope $scope, array $index, ?ResourceBudget $budget): ?array
    {
        $pending = self::names(owner: $owner, scope: $scope, budget: $budget);
        $seen = [];
        $constants = [];
        while ($pending !== []) {
            if (count($seen) >= 256 || count($pending) > 256) {
                return null;
            }
            $name = array_pop($pending);
            $entry = $index[$name] ?? null;
            if ($entry === null || isset($seen[$name]) || !$entry[0] instanceof Decl\TraitNode) {
                return null;
            }
            $seen[$name] = true;
            [$trait, $traitScope] = $entry;
            self::addConstants(trait: $trait, scope: $traitScope, constants: $constants, budget: $budget);
            foreach (self::names(owner: $trait, scope: $traitScope, budget: $budget) as $nested) {
                $pending[] = $nested;
            }
        }

        return $constants;
    }

    /** @return list<string> */
    private static function names(Decl\ClassNode|Decl\EnumNode|Decl\TraitNode $owner, NoDiscardScope $scope, ?ResourceBudget $budget): array
    {
        $names = [];
        foreach ($owner->members() as $member) {
            $budget?->checkpoint($member->span());
            if (!$member instanceof Decl\TraitUseNode) {
                continue;
            }
            foreach ($member->traits() as $trait) {
                $budget?->checkpoint($trait->span());
                $names[] = $trait instanceof NameNode ? $scope->attributeName($trait->name()) : '';
            }
        }

        return $names;
    }

    /** @param array<string, array{Decl\ClassConstantNode, NoDiscardScope}|null> $constants */
    private static function addConstants(Decl\TraitNode $trait, NoDiscardScope $scope, array &$constants, ?ResourceBudget $budget): void
    {
        foreach ($trait->members() as $member) {
            $budget?->checkpoint($member->span());
            if ($member instanceof Decl\ClassConstantNode) {
                $name = $member->name();
                $constants[$name] = array_key_exists($name, $constants) ? null : [$member, $scope];
            }
        }
    }
}
