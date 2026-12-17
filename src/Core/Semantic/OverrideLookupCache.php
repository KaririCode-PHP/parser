<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Enum\Visibility;

/**
 * Bounded, per-pass memoization for immutable declaration trees.
 * Preconditions: one immutable declaration index per pass, no resource budget.
 * Owner and scope identities are retained by the caller for the whole pass.
 * Thread-safety: local to one pass; not shared.
 * Side effects: retains bounded lookup summaries, never loads PHP classes.
 * Example: $cache = new OverrideLookupCache().
 * References: PHP 8.6 Override constant composition; PERF-E.1.
 * A null composition stays unknown.
 *
 * @internal
 */
final class OverrideLookupCache
{
    private const int MAX_OWNERS = 64;
    private const int MAX_ENTRIES = 4096;

    /** @var array<int, array{declared: array<string, true>, visible: array<string, true>, traits: bool}> */
    private array $members = [];

    /** @var array<string, array<string, array{Decl\ClassConstantNode, NoDiscardScope}|null>|null> */
    private array $compositions = [];

    private int $memberEntries = 0;
    private int $compositionEntries = 0;

    /** @return array{declared: array<string, true>, visible: array<string, true>, traits: bool} */
    public function members(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode $owner): array
    {
        $key = spl_object_id($owner);
        if (isset($this->members[$key])) {
            return $this->members[$key];
        }

        $declared = [];
        $visible = [];
        $traits = false;
        foreach ($owner->members() as $member) {
            if ($member instanceof Decl\TraitUseNode) {
                $traits = true;
            } elseif ($member instanceof Decl\ClassConstantNode || $member instanceof Decl\EnumCaseNode) {
                $declared[$member->name()] = true;
                if ($member instanceof Decl\ClassConstantNode && $member->visibility() !== Visibility::Private) {
                    $visible[$member->name()] = true;
                }
            }
        }

        $result = ['declared' => $declared, 'visible' => $visible, 'traits' => $traits];
        $size = count($declared) + count($visible);
        if (count($this->members) < self::MAX_OWNERS && $this->memberEntries + $size <= self::MAX_ENTRIES) {
            $this->members[$key] = $result;
            $this->memberEntries += $size;
        }

        return $result;
    }

    /**
     * @param array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null> $index
     * @return array<string, array{Decl\ClassConstantNode, NoDiscardScope}|null>|null
     */
    public function composition(Decl\ClassNode|Decl\EnumNode $owner, NoDiscardScope $scope, array $index): ?array
    {
        $key = spl_object_id($owner) . ':' . spl_object_id($scope);
        if (array_key_exists($key, $this->compositions)) {
            return $this->compositions[$key];
        }

        $result = OverrideTraitConstants::collect(owner: $owner, scope: $scope, index: $index, budget: null);
        $size = $result === null ? 0 : count($result);
        if (count($this->compositions) < self::MAX_OWNERS && $this->compositionEntries + $size <= self::MAX_ENTRIES) {
            $this->compositions[$key] = $result;
            $this->compositionEntries += $size;
        }

        return $result;
    }
}
