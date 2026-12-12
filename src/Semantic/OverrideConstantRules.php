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
use KaririCode\Parser\Semantic\Inheritance\Declaration;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Checks Override on constants and enum cases against bounded same-file ancestry.
 *
 * Preconditions: parsed declarations with bounded, conservative same-file resolution.
 * Thread-safety: stateless, indexes are local to the pass.
 * Side effects: emits diagnostics; observes the shared resource budget.
 * Example: OverrideConstantRules::check($ast, $bag, $context).
 * References: PHP 8.6 RFC override_constants.
 *
 * @internal
 */
final class OverrideConstantRules
{
    public static function check(Node $ast, DiagnosticBag $bag, SemanticContext $context): void
    {
        $entries = self::declarations(nodes: $ast->children(), scope: new NoDiscardScope(''), budget: $context->budget);
        $index = self::index($entries);
        $cache = $context->budget === null ? new OverrideLookupCache() : null;

        foreach ($entries as [$owner, $scope]) {
            self::checkOwner(owner: $owner, scope: $scope, bag: $bag, state: [$index, $context, $cache]);
            self::checkComposition(owner: $owner, scope: $scope, bag: $bag, state: [$index, $context, $cache]);
        }
    }

    /**
     * @param list<Node> $nodes
     * @return list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope, bool}>
     */
    private static function declarations(array $nodes, NoDiscardScope $scope, ?ResourceBudget $budget): array
    {
        $entries = [];
        foreach ($nodes as $node) {
            $budget?->checkpoint($node->span());
            if ($node instanceof Decl\NamespaceNode) {
                $scope = new NoDiscardScope($node->name() ?? '');
                if (self::hasNamespaceBody($node)) {
                    self::appendEntries($entries, self::declarations(nodes: $node->statements(), scope: $scope, budget: $budget));
                    $scope = new NoDiscardScope('');
                }
            } elseif ($node instanceof Decl\UseNode || $node instanceof UseGroupNode) {
                self::import(node: $node, scope: $scope, budget: $budget);
            } else {
                if (self::isClassLike($node)) {
                    $entries[] = [$node, clone $scope, true];
                }
                foreach (self::nestedDeclarations(nodes: $node->children(), scope: $scope, budget: $budget) as $entry) {
                    $entries[] = $entry;
                }
            }
        }

        return $entries;
    }

    /**
     * Nested names are deliberately not treated as unconditional definitions.
     * Anonymous owners are checked but never indexed under an empty name.
     * @param list<Node> $nodes
     * @return \Generator<int, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope, bool}>
     */
    private static function nestedDeclarations(array $nodes, NoDiscardScope $scope, ?ResourceBudget $budget): \Generator
    {
        $pending = $nodes;
        while ($pending !== []) {
            $node = array_pop($pending);
            $budget?->checkpoint($node->span());
            if (self::isClassLike($node)) {
                yield [$node, clone $scope, false];
            }
            foreach (CompiledChildren::of($node) as $child) {
                $pending[] = $child;
            }
        }
    }

    /**
     * @param list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope, bool}> $entries
     * @param list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope, bool}> $added
     */
    private static function appendEntries(array &$entries, array $added): void
    {
        foreach ($added as $entry) {
            $entries[] = $entry;
        }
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
     * @param list<array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope, bool}> $entries
     * @return array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>
     */
    private static function index(array $entries): array
    {
        $index = [];
        foreach ($entries as [$owner, $scope, $unconditional]) {
            if ($owner->name() === '') {
                continue;
            }
            $name = $scope->declaredFunction($owner->name());
            $index[$name] = !$unconditional || array_key_exists($name, $index) ? null : [$owner, $scope];
        }

        return $index;
    }

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state */
    private static function checkOwner(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $owner, NoDiscardScope $scope, DiagnosticBag $bag, array $state): void
    {
        [, $context] = $state;
        foreach ($owner->members() as $member) {
            $context->budget?->checkpoint($member->span());
            if (!$member instanceof Decl\ClassConstantNode && !$member instanceof Decl\EnumCaseNode) {
                continue;
            }
            $names = self::attributeNames($member, $scope);
            if (!\in_array(needle: 'override', haystack: $names, strict: true)) {
                continue;
            }
            if (!self::targets(names: $names, version: $context->targetVersion)) {
                self::report(node: $member, bag: $bag, message: 'Override on constants requires PHP 8.6');
            } elseif ($context->targetVersion === PhpVersion::Php86 && !$owner instanceof Decl\TraitNode && self::inherited(owner: $owner, scope: $scope, name: $member->name(), state: $state) === false) {
                self::report(node: $member, bag: $bag, message: self::noMatch(class: self::className($owner, $scope), constant: $member->name()));
            }
        }
    }

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state */
    private static function checkComposition(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $owner, NoDiscardScope $scope, DiagnosticBag $bag, array $state): void
    {
        [, $context, $cache] = $state;
        if ($context->targetVersion !== PhpVersion::Php86 || (!$owner instanceof Decl\ClassNode && !$owner instanceof Decl\EnumNode)) {
            return;
        }

        $constants = self::composition(owner: $owner, scope: $scope, state: $state);
        if ($constants === null) {
            return;
        }

        foreach ($constants as $name => $entry) {
            if ($entry === null || self::declaresConstant(owner: $owner, name: $name, budget: $context->budget, cache: $cache)) {
                continue;
            }
            [$member, $traitScope] = $entry;
            if (\in_array(needle: 'override', haystack: self::attributeNames($member, $traitScope), strict: true) && self::inherited(owner: $owner, scope: $scope, name: $name, state: $state) === false) {
                self::report(node: $owner, bag: $bag, message: self::noMatch(class: self::className($owner, $scope), constant: $name));
            }
        }
    }

    private static function declaresConstant(Decl\ClassNode|Decl\EnumNode $owner, string $name, ?ResourceBudget $budget, ?OverrideLookupCache $cache): bool
    {
        if ($cache !== null) {
            return isset($cache->members($owner)['declared'][$name]);
        }

        foreach ($owner->members() as $member) {
            $budget?->checkpoint($member->span());
            if (($member instanceof Decl\ClassConstantNode || $member instanceof Decl\EnumCaseNode) && $member->name() === $name) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the resolved lower-case names of the attributes of $member */
    private static function attributeNames(Decl\ClassConstantNode|Decl\EnumCaseNode $member, NoDiscardScope $scope): array
    {
        $names = [];
        foreach ($member->attributeGroups() as $group) {
            foreach ($group->attributes() as $attribute) {
                $names[] = $scope->attributeName($attribute->name());
            }
        }

        return $names;
    }

    /**
     * Whether $version lets Override target a constant: PHP 8.6 does; PHP
     * 8.5 checks the target of an attribute that #[\DelayedTargetValidation]
     * accompanies at run time, not while it compiles.
     *
     * @param list<string> $names
     */
    private static function targets(array $names, PhpVersion $version): bool
    {
        return $version === PhpVersion::Php86 || ($version === PhpVersion::Php85 && \in_array(needle: 'delayedtargetvalidation', haystack: $names, strict: true));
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
     * @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state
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
            $match = self::matchingMember(owner: $parent, scope: $parentScope, name: $name, state: $state);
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

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state */
    private static function matchingMember(Decl\ClassNode|Decl\InterfaceNode $owner, NoDiscardScope $scope, string $name, array $state): ?bool
    {
        [, $context, $cache] = $state;
        if ($cache !== null) {
            return self::matchingCachedMember(owner: $owner, scope: $scope, name: $name, state: [$state[0], $context, $cache]);
        }

        $hasTraits = false;
        foreach ($owner->members() as $member) {
            $context->budget?->checkpoint($member->span());
            if ($member instanceof Decl\TraitUseNode) {
                $hasTraits = true;
            } elseif ($member instanceof Decl\ClassConstantNode && $member->name() === $name && $member->visibility() !== Visibility::Private) {
                return true;
            }
        }

        return $hasTraits && $owner instanceof Decl\ClassNode
            ? self::matchingTraitConstant(owner: $owner, scope: $scope, name: $name, state: $state)
            : false;
    }

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, OverrideLookupCache} $state */
    private static function matchingCachedMember(Decl\ClassNode|Decl\InterfaceNode $owner, NoDiscardScope $scope, string $name, array $state): ?bool
    {
        $members = $state[2]->members($owner);
        if (isset($members['visible'][$name])) {
            return true;
        }

        return $members['traits'] && $owner instanceof Decl\ClassNode
            ? self::matchingTraitConstant(owner: $owner, scope: $scope, name: $name, state: $state)
            : false;
    }

    /**
     * @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state
     * @return array<string, array{Decl\ClassConstantNode, NoDiscardScope}|null>|null
     */
    private static function composition(Decl\ClassNode|Decl\EnumNode $owner, NoDiscardScope $scope, array $state): ?array
    {
        [$index, $context, $cache] = $state;

        return $cache === null
            ? OverrideTraitConstants::collect(owner: $owner, scope: $scope, index: $index, budget: $context->budget)
            : $cache->composition(owner: $owner, scope: $scope, index: $index);
    }

    /** @param array{array<string, array{Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode, NoDiscardScope}|null>, SemanticContext, ?OverrideLookupCache} $state */
    private static function matchingTraitConstant(Decl\ClassNode $owner, NoDiscardScope $scope, string $name, array $state): ?bool
    {
        $constants = self::composition(owner: $owner, scope: $scope, state: $state);
        if ($constants === null) {
            return null;
        }
        if (!array_key_exists($name, $constants)) {
            return false;
        }
        $entry = $constants[$name];

        return $entry === null ? null : $entry[0]->visibility() !== Visibility::Private;
    }

    /** zend_inheritance_check_override() on a constant: the class that holds it, a trait's using class. */
    private static function noMatch(string $class, string $constant): string
    {
        return "{$class}::{$constant} has #[\\Override] attribute, but no matching parent constant exists";
    }

    /**
     * The class name Zend prints: as declared, or for an anonymous class
     * what zend_generate_anon_class_name() makes before its NUL byte.
     */
    private static function className(Decl\ClassNode|Decl\InterfaceNode|Decl\EnumNode|Decl\TraitNode $owner, NoDiscardScope $scope): string
    {
        if (!$owner instanceof Decl\ClassNode || !$owner->isAnonymous()) {
            return $scope->declaredName($owner->name());
        }
        $parent = $owner->extends_();
        $interface = $owner->implements_()[0] ?? null;

        return Declaration::anonymous(parent: $parent instanceof NameNode ? $scope->className($parent->name()) : null, interface: $interface instanceof NameNode ? $scope->className($interface->name()) : null);
    }

    private static function report(Node $node, DiagnosticBag $bag, string $message): void
    {
        $bag->error(code: DiagnosticCode::TYPE_MISMATCH, pass: PassKind::TypeCheck, message: $message, span: $node->span());
    }
}
