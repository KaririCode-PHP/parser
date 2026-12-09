<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\Inheritance\NameScope;
use KaririCode\Parser\ValueObject\SemanticContext;
use KaririCode\Parser\ValueObject\Span;

/**
 * Checks locally provable PHP declaration type constraints across PHP 8.4-8.6.
 *
 * Preconditions: a parsed declaration node and enclosing class-scope state.
 * Thread-safety: stateless for static entry points; DNF helper state is local to one check.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: TypeDeclarationRules::checkOwner(node: $param, classScope: 0, bag: $bag, context: new SemanticContext()).
 * References: SPEC-001 (9824); Zend/zend_compile.c zend_compile_typename().
 *
 * @internal
 */
final class TypeDeclarationRules
{
    public const int SCOPE_NONE = 0;
    public const int SCOPE_CLASS_NO_PARENT = 1;
    public const int SCOPE_CLASS_WITH_PARENT = 2;
    public const int FLAG_IN_NAMESPACE = 4;

    private const int SCOPE_MASK = 3;

    private const array BUILTIN = [
        'int' => true, 'float' => true, 'string' => true, 'bool' => true,
        'array' => true, 'iterable' => true, 'object' => true, 'mixed' => true,
        'null' => true, 'true' => true, 'false' => true, 'callable' => true,
        'void' => true, 'never' => true,
    ];

    private const array RELATIVE = [
        'self' => true, 'parent' => true, 'static' => true,
    ];

    private function __construct(
        private readonly Span $span,
        private readonly ?ResourceBudget $budget,
    ) {}

    public static function classScope(Node $node, int $inherited): int
    {
        if ($node instanceof Decl\ClassNode) {
            return $node->extends_() !== null ? self::SCOPE_CLASS_WITH_PARENT : self::SCOPE_CLASS_NO_PARENT;
        }
        if ($node instanceof Decl\TraitNode) {
            return self::SCOPE_CLASS_WITH_PARENT;
        }
        if ($node instanceof Decl\InterfaceNode || $node instanceof Decl\EnumNode) {
            return self::SCOPE_CLASS_NO_PARENT;
        }
        if ($node instanceof Decl\FunctionNode) {
            return self::SCOPE_NONE;
        }

        return $inherited;
    }

    public static function checkOwner(
        Node $node,
        int $classScope,
        DiagnosticBag $bag,
        SemanticContext $context,
        ?NameScope $names = null,
    ): void {
        $type = self::declaredType($node);
        if (!$type instanceof Decl\TypeNode) {
            return;
        }

        $effectiveScope = $node instanceof Decl\FunctionNode
            ? ($classScope & self::FLAG_IN_NAMESPACE)
            : $classScope;
        $message = self::typeViolation(type: $type, owner: $node, classScope: $effectiveScope, context: $context, names: $names);
        if ($message !== null) {
            $bag->error(
                code: DiagnosticCode::INVALID_DECLARATION_TYPE,
                pass: PassKind::TypeCheck,
                message: $message,
                span: $type->span(),
            );
        }
    }

    private static function declaredType(Node $node): ?Node
    {
        return match (true) {
            $node instanceof Decl\ParamNode,
            $node instanceof Decl\PropertyNode,
            $node instanceof Decl\ClassConstantNode => $node->type(),
            $node instanceof Decl\FunctionNode,
            $node instanceof Decl\MethodNode,
            $node instanceof Expr\ClosureNode,
            $node instanceof Expr\ArrowFunctionNode => $node->returnType(),
            default => null,
        };
    }

    private static function typeViolation(
        Decl\TypeNode $type,
        Node $owner,
        int $classScope,
        SemanticContext $context,
        ?NameScope $names,
    ): ?string {
        if ($type->isUnion()) {
            return self::unionViolation(type: $type, owner: $owner, classScope: $classScope, context: $context, names: $names);
        }
        if ($type->isIntersection()) {
            return self::intersectionViolation(type: $type, classScope: $classScope, version: $context->targetVersion, names: $names, budget: $context->budget);
        }

        return self::nullableViolation($type)
            ?? self::atomicViolation(type: $type, owner: $owner, classScope: $classScope, inCompound: false);
    }

    private static function nullableViolation(Decl\TypeNode $type): ?string
    {
        if (!$type->isNullable()) {
            return null;
        }
        $name = strtolower($type->name());

        return match ($name) {
            'mixed' => 'Type mixed cannot be marked as nullable since mixed already includes null',
            'null' => 'null cannot be marked as nullable',
            'void', 'never' => "Type {$name} can only be used as a standalone type",
            default => null,
        };
    }

    private static function atomicViolation(Decl\TypeNode $type, Node $owner, int $classScope, bool $inCompound): ?string
    {
        $raw = $type->name();
        $bare = strtolower(ltrim($raw, '\\'));

        if (str_starts_with($raw, '\\') && (isset(self::BUILTIN[$bare]) || isset(self::RELATIVE[$bare]))) {
            return "Type declaration '{$bare}' must be unqualified";
        }

        return self::scopeViolation(name: $bare, classScope: $classScope)
            ?? self::contextViolation(name: $bare, owner: $owner, inCompound: $inCompound);
    }

    private static function scopeViolation(string $name, int $classScope): ?string
    {
        if (!isset(self::RELATIVE[$name])) {
            return null;
        }
        $scope = $classScope & self::SCOPE_MASK;
        if ($scope === self::SCOPE_NONE) {
            return "Cannot use \"{$name}\" when no class scope is active";
        }
        if ($name === 'parent' && $scope === self::SCOPE_CLASS_NO_PARENT) {
            return 'Cannot use "parent" when current class scope has no parent';
        }

        return null;
    }

    private static function contextViolation(string $name, Node $owner, bool $inCompound): ?string
    {
        if ($owner instanceof Decl\ParamNode) {
            return self::paramContextViolation(name: $name, owner: $owner);
        }
        if ($owner instanceof Decl\PropertyNode || $owner instanceof Decl\ClassConstantNode) {
            return self::memberContextViolation(name: $name, owner: $owner, inCompound: $inCompound);
        }

        return null;
    }

    private static function paramContextViolation(string $name, Decl\ParamNode $owner): ?string
    {
        return match (true) {
            $name === 'void', $name === 'never' => "{$name} cannot be used as a parameter type",
            $name === 'callable' && $owner->isPromoted() => "Property \${$owner->name()} cannot have type callable",
            $name === 'static' => 'Cannot use the static modifier on a parameter',
            default => null,
        };
    }

    private static function memberContextViolation(
        string $name,
        Decl\PropertyNode|Decl\ClassConstantNode $owner,
        bool $inCompound,
    ): ?string {
        if ($name !== 'callable' && ($inCompound || ($name !== 'void' && $name !== 'never'))) {
            return null;
        }
        $kind = $owner instanceof Decl\PropertyNode ? "Property \${$owner->name()}" : "Class constant {$owner->name()}";

        return "{$kind} cannot have type {$name}";
    }

    private static function unionViolation(
        Decl\TypeNode $type,
        Node $owner,
        int $classScope,
        SemanticContext $context,
        ?NameScope $names,
    ): ?string {
        $seen = [];
        /** @var list<list<string>> $intersections */
        $intersections = [];
        $span = $type->span();
        $budget = $context->budget;

        foreach ($type->parts() as $part) {
            $budget?->checkpoint($span);
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            if ($part->isIntersection()) {
                $violation = self::intersectionViolation(type: $part, classScope: $classScope, version: $context->targetVersion, names: $names, budget: $budget);
                if ($violation !== null) {
                    return $violation;
                }
                $intersections[] = self::normalizedMembers(intersection: $part, names: $names, budget: $budget);
                continue;
            }
            $violation = self::unionMemberViolation(part: $part, owner: $owner, classScope: $classScope, seen: $seen, names: $names);
            if ($violation !== null) {
                return $violation;
            }
        }

        return self::redundancy(seen: $seen, span: $span, budget: $budget)
            ?? self::dnfRedundancy(intersections: $intersections, seen: $seen, span: $span, budget: $budget);
    }

    /** @param array<string, true> $seen */
    private static function unionMemberViolation(Decl\TypeNode $part, Node $owner, int $classScope, array &$seen, ?NameScope $names): ?string
    {
        $name = strtolower($part->name());
        if ($name === 'mixed' || $name === 'void' || $name === 'never') {
            return "Type {$name} can only be used as a standalone type";
        }
        $atomic = self::atomicViolation(type: $part, owner: $owner, classScope: $classScope, inCompound: true);
        if ($atomic !== null) {
            return $atomic;
        }
        $name = self::canonicalName(raw: $part->name(), names: $names);
        if (isset($seen[$name])) {
            return "Duplicate type {$name} is redundant";
        }
        $seen[$name] = true;

        return null;
    }

    /** @param array<string, true> $seen */
    private static function redundancy(array $seen, Span $span, ?ResourceBudget $budget): ?string
    {
        $scalar = match (true) {
            isset($seen['iterable'], $seen['array']) => 'Duplicate type array is redundant',
            isset($seen['iterable'], $seen['traversable']) => 'Duplicate type Traversable is redundant',
            isset($seen['bool'], $seen['false']) => 'Duplicate type false is redundant',
            isset($seen['bool'], $seen['true']) => 'Duplicate type true is redundant',
            isset($seen['true'], $seen['false']) => 'Type contains both true and false, bool must be used instead',
            default => null,
        };
        if ($scalar !== null || !isset($seen['object'])) {
            return $scalar;
        }
        foreach ($seen as $member => $_) {
            $budget?->checkpoint($span);
            if (!isset(self::BUILTIN[$member])) {
                return "Type {$member}|object contains both object and a class type, which is redundant";
            }
        }

        return null;
    }

    /**
     * @param list<list<string>> $intersections
     * @param array<string, true> $seen
     */
    private static function dnfRedundancy(array $intersections, array $seen, Span $span, ?ResourceBudget $budget): ?string
    {
        if ($intersections !== [] && isset($seen['object'])) {
            return 'Type (' . implode('&', $intersections[0]) . ')|object contains both object and a class type, which is redundant';
        }
        foreach ($intersections as $members) {
            $budget?->checkpoint($span);
            foreach ($members as $member) {
                $budget?->checkpoint($span);
                if (isset($seen[$member])) {
                    return "Type is redundant as it is more restrictive than type {$member}";
                }
            }
        }

        if (\count($intersections) < 2) {
            return null;
        }

        return (new self(span: $span, budget: $budget))->dnfPairViolation($intersections);
    }

    /**
     * Checks duplicate and strict-subset DNF intersections using an inverted
     * member index so disjoint sets scale in O(sum |S_i|), with ResourceBudget
     * checkpoints bounding overlapping adversarial inputs.
     *
     * @param list<list<string>> $intersections
     */
    private function dnfPairViolation(array $intersections): ?string
    {
        /** @var array<string, true> $seenKeys */
        $seenKeys = [];
        /** @var array<string, list<int>> $byMember */
        $byMember = [];
        /** @var list<array<string, true>> $lookups */
        $lookups = [];

        foreach ($intersections as $index => $members) {
            $this->budget?->checkpoint($this->span);
            $key = implode('&', $members);
            if (isset($seenKeys[$key])) {
                return "Type {$key} is redundant with type {$key}";
            }
            $seenKeys[$key] = true;
            $lookups[] = array_fill_keys($members, true);
            foreach ($members as $member) {
                $this->budget?->checkpoint($this->span);
                $byMember[$member][] = $index;
            }
        }

        return $this->dnfSubsetViolation(
            intersections: $intersections,
            byMember: $byMember,
            lookups: $lookups,
        );
    }

    /**
     * @param list<list<string>> $intersections
     * @param array<string, list<int>> $byMember
     * @param list<array<string, true>> $lookups
     */
    private function dnfSubsetViolation(
        array $intersections,
        array $byMember,
        array $lookups,
    ): ?string {
        foreach ($intersections as $members) {
            $this->budget?->checkpoint($this->span);
            $candidates = $this->rarestPostingList(members: $members, byMember: $byMember);
            if (\count($candidates) < 2) {
                continue;
            }
            $sizeI = \count($members);
            foreach ($candidates as $j) {
                $this->budget?->checkpoint($this->span);
                if (\count($intersections[$j]) > $sizeI && $this->isSubsetLookup(smaller: $members, largerLookup: $lookups[$j])) {
                    return 'Type ' . implode('&', $intersections[$j]) . ' is redundant as it is more restrictive than type ' . implode('&', $members);
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $members
     * @param array<string, list<int>> $byMember
     * @return list<int>
     */
    private function rarestPostingList(array $members, array $byMember): array
    {
        $best = null;
        $bestCount = \PHP_INT_MAX;
        foreach ($members as $member) {
            $this->budget?->checkpoint($this->span);
            $list = $byMember[$member];
            $count = \count($list);
            if ($count < $bestCount) {
                $best = $list;
                $bestCount = $count;
                if ($bestCount < 2) {
                    break;
                }
            }
        }

        return $best ?? [];
    }

    /**
     * @param list<string> $smaller
     * @param array<string, true> $largerLookup
     */
    private function isSubsetLookup(array $smaller, array $largerLookup): bool
    {
        foreach ($smaller as $member) {
            $this->budget?->checkpoint($this->span);
            if (!isset($largerLookup[$member])) {
                return false;
            }
        }

        return true;
    }

    private static function intersectionViolation(Decl\TypeNode $type, int $classScope, PhpVersion $version, ?NameScope $names, ?ResourceBudget $budget): ?string
    {
        $seen = [];
        foreach ($type->parts() as $part) {
            $budget?->checkpoint($type->span());
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            $violation = self::intersectionMemberViolation(part: $part, classScope: $classScope, version: $version, seen: $seen, names: $names);
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /** @param array<string, true> $seen */
    private static function intersectionMemberViolation(
        Decl\TypeNode $part,
        int $classScope,
        PhpVersion $version,
        array &$seen,
        ?NameScope $names,
    ): ?string {
        $raw = $part->name();
        $bare = strtolower(ltrim($raw, '\\'));
        if (str_starts_with($raw, '\\') && (isset(self::BUILTIN[$bare]) || isset(self::RELATIVE[$bare]))) {
            return "Type declaration '{$bare}' must be unqualified";
        }
        if (self::forbiddenInIntersection(bare: $bare, version: $version)) {
            return "Type {$bare} cannot be part of an intersection type";
        }
        $scope = self::scopeViolation(name: $bare, classScope: $classScope);
        if ($scope !== null) {
            return $scope;
        }
        $name = self::canonicalName(raw: $raw, names: $names);
        if (isset($seen[$name])) {
            return "Duplicate type {$name} is redundant";
        }
        $seen[$name] = true;

        return null;
    }

    private static function forbiddenInIntersection(string $bare, PhpVersion $version): bool
    {
        return isset(self::BUILTIN[$bare])
            || $bare === 'static'
            || ($version === PhpVersion::Php84 && isset(self::RELATIVE[$bare]));
    }

    /** Built-in and relative names are not class imports. Class identity is lexical, never runtime-resolved. */
    private static function canonicalName(string $raw, ?NameScope $names): string
    {
        $lower = strtolower($raw);
        if (isset(self::BUILTIN[$lower]) || isset(self::RELATIVE[$lower])) {
            return $lower;
        }

        if ($names !== null) {
            return strtolower($names->className($raw));
        }

        return str_starts_with($lower, 'namespace\\') ? substr($lower, 10) : ltrim($lower, '\\');
    }

    /** @return list<string> */
    private static function normalizedMembers(Decl\TypeNode $intersection, ?NameScope $names, ?ResourceBudget $budget): array
    {
        $members = [];
        foreach ($intersection->parts() as $part) {
            $budget?->checkpoint($intersection->span());
            if ($part instanceof Decl\TypeNode) {
                $members[] = self::canonicalName(raw: $part->name(), names: $names);
            }
        }
        sort($members);

        return $members;
    }
}
