<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Checks Override on constants and enum cases against bounded same-file ancestry.
 *
 * Preconditions: parsed unconditional namespace-level declarations.
 * Thread-safety: stateless, indexes are local to the pass.
 * Side effects: emits diagnostics; observes the shared resource budget.
 * Example: OverrideConstantRules::check($ast, $bag, $context).
 * References: PHP 8.6 RFC override_constants.
 */
final class OverrideConstantRules
{
    public static function check(Node $ast, DiagnosticBag $bag, SemanticContext $context): void
    {
        $entries = self::declarations(nodes: $ast->children(), scope: new NoDiscardScope(''), budget: $context->budget);
        $index = self::index($entries);

        foreach ($entries as [$owner, $scope]) {
            self::checkOwner(owner: $owner, scope: $scope, bag: $bag, state: [$index, $context]);
        }
    }

    /**
     * @param list<Node> $nodes
     * @return list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}>
     */
    private static function declarations(array $nodes, NoDiscardScope $scope, ?ResourceBudget $budget): array
    {
        $entries = [];
        foreach ($nodes as $node) {
            $budget?->checkpoint($node->span());
            if ($node instanceof Decl\NamespaceNode) {
                $scope = new NoDiscardScope($node->name() ?? '');
                if (self::hasNamespaceBody($node)) {
                    $entries = [...$entries, ...self::declarations(nodes: $node->statements(), scope: $scope, budget: $budget)];
                    $scope = new NoDiscardScope('');
                }
            } elseif ($node instanceof Decl\UseNode || $node instanceof UseGroupNode) {
                self::import(node: $node, scope: $scope, budget: $budget);
            } elseif (self::isClassLike($node)) {
                $entries[] = [$node, clone $scope];
            }
        }

        return $entries;
    }

    private static function hasNamespaceBody(Decl\NamespaceNode $node): bool
    {
        return $node->attribute('bracedNamespace') === true || $node->statements() !== [];
    }

    /** @phpstan-assert-if-true Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $node
     * @psalm-assert-if-true Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $node
     */
    private static function isClassLike(Node $node): bool
    {
        return $node instanceof Decl\ClassNode || $node instanceof Decl\InterfaceNode || $node instanceof Decl\EnumNode || $node instanceof Decl\TraitNode;
    }

    private static function import(Decl\UseNode|UseGroupNode $node, NoDiscardScope $scope, ?ResourceBudget $budget): void
    {
        foreach ($node instanceof Decl\UseNode ? [$node] : $node->uses() as $use) {
            $budget?->checkpoint($use->span());
            $scope->import($use);
        }
    }

    /**
     * @param list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}> $entries
     * @return array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>
     */
    private static function index(array $entries): array
    {
        $index = [];
        foreach ($entries as [$owner, $scope]) {
            $name = $scope->declaredFunction($owner->name());
            $index[$name] = array_key_exists($name, $index) ? null : [$owner, $scope];
        }

        return $index;
    }

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext} $state */
    private static function checkOwner(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $owner, NoDiscardScope $scope, DiagnosticBag $bag, array $state): void
    {
        [, $context] = $state;
        foreach ($owner->members() as $member) {
            $context->budget?->checkpoint($member->span());
            if (!$member instanceof Decl\ClassConstantNode && !$member instanceof Decl\EnumCaseNode) {
                continue;
            }
            if (!self::hasOverride($member, $scope)) {
                continue;
            }
            if ($context->targetVersion !== PhpVersion::Php86) {
                self::report(node: $member, bag: $bag, message: 'Override on constants requires PHP 8.6');
            } elseif (!$owner instanceof Decl\TraitNode && self::inherited(owner: $owner, scope: $scope, name: $member->name(), state: $state) === false) {
                self::report(node: $member, bag: $bag, message: 'Override constant has no matching inherited constant');
            }
        }
    }

    private static function hasOverride(Decl\ClassConstantNode|Decl\EnumCaseNode $member, NoDiscardScope $scope): bool
    {
        foreach ($member->attributeGroups() as $group) {
            foreach ($group->attributes() as $attribute) {
                if ($scope->attributeName($attribute->name()) === 'override') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<Node> */
    private static function parents(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode $owner): array
    {
        return match (true) {
            $owner instanceof Decl\InterfaceNode => $owner->extends_(),
            $owner instanceof Decl\EnumNode => $owner->implements_(),
            default => [...($owner->extends_() === null ? [] : [$owner->extends_()]), ...$owner->implements_()],
        };
    }

    /**
     * true: matching non-private constant; false: closed ancestry without a match;
     * null: unresolved, ambiguous, cyclic, trait-dependent or bounded-out ancestry.
     * @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext} $state
     */
    private static function inherited(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode $owner, NoDiscardScope $scope, string $name, array $state): ?bool
    {
        [$index, $context] = $state;
        $pending = self::parentNames($owner, $scope);
        $seen = [];
        $unknown = false;
        while ($pending !== []) {
            if (self::searchLimit($seen, $pending)) {
                return null;
            }
            $key = array_pop($pending);
            if (isset($seen[$key]) || !isset($index[$key])) {
                $unknown = true;

                continue;
            }
            $seen[$key] = true;
            [$parent, $parentScope] = $index[$key];
            $context->budget?->checkpoint($parent->span());
            if ($parent instanceof Decl\TraitNode || $parent instanceof Decl\EnumNode) {
                $unknown = true;

                continue;
            }
            $match = self::matchingMember(owner: $parent, name: $name, budget: $context->budget);
            if ($match === true) {
                return true;
            }
            $unknown = $unknown || $match === null;
            $pending = [...$pending, ...self::parentNames($parent, $parentScope)];
        }

        return $unknown ? null : false;
    }

    /** @param array<string, true> $seen
     * @param list<string> $pending
     */
    private static function searchLimit(array $seen, array $pending): bool
    {
        return count($seen) >= 256 || count($pending) > 256;
    }

    /** @return list<string> */
    private static function parentNames(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode $owner, NoDiscardScope $scope): array
    {
        $names = [];
        foreach (self::parents($owner) as $parent) {
            $names[] = $parent instanceof NameNode ? $scope->attributeName($parent->name()) : '';
        }

        return $names;
    }

    private static function matchingMember(Decl\ClassNode|Decl\InterfaceNode $owner, string $name, ?ResourceBudget $budget): ?bool
    {
        $unknown = false;
        foreach ($owner->members() as $member) {
            $budget?->checkpoint($member->span());
            if ($member instanceof Decl\TraitUseNode) {
                $unknown = true;
            } elseif ($member instanceof Decl\ClassConstantNode && $member->name() === $name && $member->visibility() !== Visibility::Private) {
                return true;
            }
        }

        return $unknown ? null : false;
    }

    private static function report(Node $node, DiagnosticBag $bag, string $message): void
    {
        $bag->error(code: DiagnosticCode::TYPE_MISMATCH, pass: PassKind::TypeCheck, message: $message, span: $node->span());
    }
}
