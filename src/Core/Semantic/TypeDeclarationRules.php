<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\Inheritance\TypeShape;
use KaririCode\Parser\ValueObject\Span;

/**
 * Checks locally provable PHP declaration type constraints across PHP 8.4-8.6.
 *
 * Preconditions: a parsed declaration node and enclosing class-scope state.
 * Thread-safety: stateless for static entry points; DNF helper state is local to one check.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: TypeDeclarationRules::checkOwner(node: $param, bag: $bag, scope: $scope).
 * References: SPEC-001 (9824); Zend/zend_compile.c zend_compile_typename().
 *
 * @internal
 */
final class TypeDeclarationRules
{
    public const int SCOPE_NONE = 0;
    public const int SCOPE_CLASS_NO_PARENT = 1;
    public const int SCOPE_CLASS_WITH_PARENT = 2;

    private const array BUILTIN = [
        'int' => true, 'float' => true, 'string' => true, 'bool' => true,
        'array' => true, 'iterable' => true, 'object' => true, 'mixed' => true,
        'null' => true, 'true' => true, 'false' => true, 'callable' => true,
        'void' => true, 'never' => true,
    ];

    private const array RELATIVE = [
        'self' => true, 'parent' => true, 'static' => true,
    ];

    /** zend_lookup_builtin_type_by_name(): the names Zend reads as built-in types; PHP 8.5 adds `static`. */
    private const array BUILTIN_NAMES = [
        'null' => true, 'true' => true, 'false' => true, 'int' => true, 'float' => true, 'string' => true,
        'bool' => true, 'void' => true, 'never' => true, 'iterable' => true, 'object' => true, 'mixed' => true,
    ];

    /** zend_is_reserved_class_name(): the words no class name may end in. */
    private const array RESERVED_NAMES = [
        'bool' => true, 'false' => true, 'float' => true, 'int' => true, 'null' => true, 'parent' => true,
        'self' => true, 'static' => true, 'string' => true, 'true' => true, 'void' => true, 'never' => true,
        'iterable' => true, 'object' => true, 'mixed' => true,
    ];

    /** zend_is_reserved_class_name() before PHP 8.5: whether no class may be named $name, whatever its case. */
    public static function isReservedClassName(string $name): bool
    {
        return isset(self::RESERVED_NAMES[strtolower($name)]);
    }

    /** The words PHP 8.5 adds to the reserved ones. */
    private const array RESERVED_FROM_PHP85 = ['array' => true, 'callable' => true];

    /**
     * Type keywords no built-in name spells: a class Zend allows by such a
     * name (`\array` under 8.4) is a class to it, never the keyword's type,
     * so its canonical name keeps a `\` (shown()).
     */
    private const array KEYWORDS = ['array' => true, 'callable' => true, 'static' => true];

    /** Types that stand alone, with Zend's message for each: its wording differs per type. */
    private const array STANDALONE = [
        'mixed' => 'Type mixed can only be used as a standalone type',
        'void' => 'Void can only be used as a standalone type',
        'never' => 'never can only be used as a standalone type',
    ];

    private function __construct(
        private readonly Span $span,
        private readonly ?ResourceBudget $budget,
    ) {}

    /** The class scope a class-like opens; functions and closures set theirs where the type checker enters them. */
    public static function classScope(Decl\ClassNode|Decl\InterfaceNode|Decl\TraitNode|Decl\EnumNode $node): int
    {
        if ($node instanceof Decl\ClassNode) {
            return $node->extends_() !== null ? self::SCOPE_CLASS_WITH_PARENT : self::SCOPE_CLASS_NO_PARENT;
        }

        return $node instanceof Decl\TraitNode ? self::SCOPE_CLASS_WITH_PARENT : self::SCOPE_CLASS_NO_PARENT;
    }

    public static function checkOwner(
        Node $node,
        DiagnosticBag $bag,
        TypeDeclarationScope $scope,
    ): void {
        $type = self::declaredType($node);
        if (!$type instanceof Decl\TypeNode) {
            return;
        }

        $message = self::typeViolation(type: $type, owner: $node, scope: $scope);
        if ($message === null) {
            $message = self::defaultViolation(owner: $node, type: $type, scope: $scope);
        }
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
        TypeDeclarationScope $scope,
    ): ?string {
        if ($type->isUnion()) {
            return self::unionViolation(type: $type, owner: $owner, scope: $scope);
        }
        if ($type->isIntersection()) {
            return self::intersectionViolation(type: $type, scope: $scope);
        }

        return self::nullableViolation($type)
            ?? self::atomicViolation(type: $type, owner: $owner, scope: $scope);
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
            'void', 'never' => self::STANDALONE[$name],
            default => null,
        };
    }

    /**
     * A name in a type as zend_compile_single_typename() compiles it. A
     * qualified built-in type, `static` among them from PHP 8.5, must be
     * unqualified. `self`, `parent` and `static`, `namespace\` or not, need
     * the class scope they name: Zend reads them by their string alone
     * (zend_get_class_fetch_type_ast()). Zend resolves any other name as a
     * class: `\self`, `\parent` and `\static` name none
     * (zend_resolve_class_name()), and no class name may end in a reserved
     * word (zend_assert_valid_class_name()).
     */
    private static function nameViolation(string $raw, TypeDeclarationScope $scope): ?string
    {
        $prefix = ClassNameRules::prefixLength($raw);
        $name = strtolower(substr($raw, $prefix));
        if ($prefix !== 0 && self::isBuiltinName(name: $name, version: $scope->context->targetVersion)) {
            return "Type declaration '{$name}' must be unqualified";
        }
        if ($prefix !== 1 && isset(self::RELATIVE[$name])) {
            return self::scopeViolation(name: $name, classScope: $scope->classScope);
        }

        return ClassNameRules::message($raw) ?? self::reservedViolation(raw: $raw, prefix: $prefix, scope: $scope);
    }

    private static function isBuiltinName(string $name, PhpVersion $version): bool
    {
        return isset(self::BUILTIN_NAMES[$name]) || ($name === 'static' && $version !== PhpVersion::Php84);
    }

    /** zend_assert_valid_class_name(): the class a type names, resolved, may not end in a reserved word. */
    private static function reservedViolation(string $raw, int $prefix, TypeDeclarationScope $scope): ?string
    {
        if ($prefix === 0 && isset(self::BUILTIN[strtolower($raw)])) {
            return null;
        }
        $class = $scope->names?->className($raw) ?? substr($raw, $prefix);
        $separator = strrpos($class, '\\');
        $word = strtolower($separator === false ? $class : substr($class, $separator + 1));
        $php84 = $scope->context->targetVersion === PhpVersion::Php84;
        if (!isset(self::RESERVED_NAMES[$word]) && ($php84 || !isset(self::RESERVED_FROM_PHP85[$word]))) {
            return null;
        }

        return "Cannot use \"{$class}\" as a type name as it is reserved";
    }

    private static function atomicViolation(Decl\TypeNode $type, Node $owner, TypeDeclarationScope $scope): ?string
    {
        $raw = $type->name();
        $violation = self::nameViolation(raw: $raw, scope: $scope);
        if ($violation !== null || ClassNameRules::prefixLength($raw) !== 0) {
            return $violation;
        }

        return self::contextViolation(name: strtolower($raw), owner: $owner, scope: $scope);
    }

    /** zend_ensure_valid_class_fetch_type(): self, parent and static need the class scope they name. */
    public static function scopeViolation(string $name, int $classScope): ?string
    {
        if (!isset(self::RELATIVE[$name])) {
            return null;
        }
        if ($classScope === self::SCOPE_NONE) {
            return "Cannot use \"{$name}\" when no class scope is active";
        }
        if ($name === 'parent' && $classScope === self::SCOPE_CLASS_NO_PARENT) {
            return 'Cannot use "parent" when current class scope has no parent';
        }

        return null;
    }

    private static function contextViolation(string $name, Node $owner, TypeDeclarationScope $scope): ?string
    {
        if ($owner instanceof Decl\ParamNode) {
            return self::paramContextViolation(name: $name, owner: $owner, scope: $scope);
        }
        if ($owner instanceof Decl\PropertyNode || $owner instanceof Decl\ClassConstantNode) {
            return self::memberContextViolation(name: $name, owner: $owner, scope: $scope);
        }

        return null;
    }

    private static function paramContextViolation(string $name, Decl\ParamNode $owner, TypeDeclarationScope $scope): ?string
    {
        return match (true) {
            $name === 'void', $name === 'never' => "{$name} cannot be used as a parameter type",
            $name === 'callable' && $owner->isPromoted() => "Property {$scope->relativeNames[2]}::\${$owner->name()} cannot have type " . self::printed(type: $owner->type(), scope: $scope),
            $name === 'static' => 'Cannot use the static modifier on a parameter',
            default => null,
        };
    }

    /** zend_compile_prop_decl() and zend_compile_class_const_decl(): no callable, void or never in the type. */
    private static function memberContextViolation(string $name, Decl\PropertyNode|Decl\ClassConstantNode $owner, TypeDeclarationScope $scope): ?string
    {
        // A union's void or never never gets here: unionMemberViolation() rejects it, atomicViolation() a qualified one.
        if ($name !== 'callable' && $name !== 'void' && $name !== 'never') {
            return null;
        }
        $class = $scope->relativeNames[2];
        $kind = $owner instanceof Decl\PropertyNode ? "Property {$class}::\${$owner->name()}" : "Class constant {$class}::{$owner->name()}";

        return "{$kind} cannot have type " . self::printed(type: $owner->type(), scope: $scope);
    }

    /**
     * zend_mark_function_as_generator() on a generator's declared type, a
     * get hook's its property's ($type) and a set hook's void ($void): it
     * takes an object or `mixed`, or Traversable, Iterator or Generator
     * among the class names it resolved; null without a type.
     */
    public static function generatorError(?Node $type, bool $void, TypeDeclarationScope $scope): ?string
    {
        $shape = $void ? new TypeShape(names: [], mask: TypeShape::VOID) : self::shape(type: $type, scope: $scope);

        if ($shape === null || $shape->allows(TypeShape::OBJECT) || array_any($shape->names, self::isGeneratorClass(...))) {
            return null;
        }

        return "Generator return type must be a supertype of Generator, {$shape->toString()} given";
    }

    /** @param string|list<string> $name a class name, or the members of a bracketed intersection */
    private static function isGeneratorClass(string|array $name): bool
    {
        return \is_string($name) && \in_array(needle: strtolower($name), haystack: ['traversable', 'iterator', 'generator'], strict: true);
    }

    /**
     * A declared type as Zend's messages print it (zend_type_to_string()):
     * its class names resolved; `self` and `parent` as the class and its
     * parent where PHP 8.5 puts them, else as written (`SELF`).
     */
    private static function printed(?Node $type, TypeDeclarationScope $scope): string
    {
        return self::shape(type: $type, scope: $scope)?->toString() ?? '';
    }

    private static function shape(?Node $type, TypeDeclarationScope $scope): ?TypeShape
    {
        $names = $scope->names;

        return TypeShape::fromNode($type, static fn(string $name): string => match (strtolower($name)) {
            'self'   => $scope->relativeNames[0] ?? $name,
            'parent' => $scope->relativeNames[1] ?? $name,
            default  => $names?->className($name) ?? ltrim($name, '\\'),
        });
    }

    /** Only check values whose literal type is known without evaluating user code. */
    private static function defaultViolation(Node $owner, Decl\TypeNode $type, TypeDeclarationScope $scope): ?string
    {
        if (!$owner instanceof Decl\ParamNode && !$owner instanceof Decl\PropertyNode && !$owner instanceof Decl\ClassConstantNode) {
            return null;
        }
        $value = $owner instanceof Decl\ClassConstantNode ? $owner->value() : $owner->default_();
        $kind = self::literalKind($value);
        if ($kind === null || self::implicitNullable($owner, $kind)) {
            return null;
        }

        $shape = self::shape(type: $type, scope: $scope);
        $accepted = $kind === TypeShape::LONG ? TypeShape::LONG | TypeShape::DOUBLE : $kind;
        if ($shape === null || $shape->allows($accepted)) {
            return null;
        }

        return self::defaultMessage(owner: $owner, kind: $kind, type: $shape, class: $scope->relativeNames[2]);
    }

    private static function implicitNullable(Node $owner, int $kind): bool
    {
        return $kind === TypeShape::NULL && $owner instanceof Decl\ParamNode && !$owner->isPromoted();
    }

    private static function literalKind(?Node $value): ?int
    {
        if ($value instanceof Expr\ArrayLiteralNode) {
            return self::literalArray($value) ? TypeShape::ARRAY : null;
        }
        if ($value instanceof Expr\UnaryNode && in_array(needle: $value->operator(), haystack: [TokenKind::Minus, TokenKind::Plus], strict: true)) {
            $operand = $value->operand();
            $kind = $operand instanceof Expr\LiteralNode ? self::scalarKind($operand) : null;

            return $kind === TypeShape::LONG || $kind === TypeShape::DOUBLE ? $kind : null;
        }

        return $value instanceof Expr\LiteralNode ? self::scalarKind($value) : null;
    }

    /** Zend defers an array containing unresolved constants. */
    private static function literalArray(Expr\ArrayLiteralNode $array): bool
    {
        foreach ($array->items() as $item) {
            if ($item === null || $item->isUnpack()) {
                return false;
            }
            $key = $item->key();
            if ($key !== null && (!$key instanceof Expr\LiteralNode || self::scalarKind($key) === null)) {
                return false;
            }
            $value = $item->value();
            if (!$value instanceof Expr\LiteralNode || self::scalarKind($value) === null) {
                return false;
            }
        }

        return true;
    }

    private static function scalarKind(Expr\LiteralNode $value): ?int
    {
        return match ($value->literalKind()) {
            TokenKind::KwNull => TypeShape::NULL,
            TokenKind::KwTrue => TypeShape::TRUE,
            TokenKind::KwFalse => TypeShape::FALSE,
            TokenKind::LiteralInteger => is_float(IntegerLiteralValue::parse($value->value())) ? TypeShape::DOUBLE : TypeShape::LONG,
            TokenKind::LiteralFloat => TypeShape::DOUBLE,
            TokenKind::MagicLine => TypeShape::LONG,
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => TypeShape::STRING,
            default => null,
        };
    }

    private static function defaultMessage(
        Decl\ParamNode|Decl\PropertyNode|Decl\ClassConstantNode $owner,
        int $kind,
        TypeShape $type,
        string $class,
    ): string {
        $expected = $type->toString();
        if ($kind === TypeShape::NULL && $owner instanceof Decl\PropertyNode && !$type->intersection) {
            $nullable = (new TypeShape($type->names, $type->mask | TypeShape::NULL))->toString();

            return "Default value for property of type {$expected} may not be null. Use the nullable type {$nullable} to allow null default value";
        }
        $actual = match ($kind) {
            TypeShape::TRUE, TypeShape::FALSE => $owner instanceof Decl\PropertyNode ? (new TypeShape([], $kind))->toString() : 'bool',
            default => (new TypeShape([], $kind))->toString(),
        };
        $where = match (true) {
            $owner instanceof Decl\ParamNode => "default value for parameter \$" . $owner->name(),
            $owner instanceof Decl\PropertyNode => "default value for property {$class}::\$" . $owner->name(),
            default => "value for class constant {$class}::" . $owner->name(),
        };

        return "Cannot use {$actual} as {$where} of type {$expected}";
    }

    private static function unionViolation(
        Decl\TypeNode $type,
        Node $owner,
        TypeDeclarationScope $scope,
    ): ?string {
        $seen = [];
        /** @var list<list<string>> $intersections */
        $intersections = [];
        $span = $type->span();
        $budget = $scope->context->budget;

        foreach ($type->parts() as $part) {
            $budget?->checkpoint($span);
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            if ($part->isIntersection()) {
                $violation = self::intersectionViolation(type: $part, scope: $scope);
                if ($violation !== null) {
                    return $violation;
                }
                $intersections[] = self::normalizedMembers(intersection: $part, scope: $scope, budget: $budget);
                continue;
            }
            $violation = self::unionMemberViolation(part: $part, owner: $owner, seen: $seen, scope: $scope);
            if ($violation !== null) {
                return $violation;
            }
        }

        return self::redundancy(seen: $seen, span: $span, budget: $budget)
            ?? self::dnfRedundancy(intersections: $intersections, seen: $seen, span: $span, budget: $budget);
    }

    /** @param array<string, true> $seen */
    private static function unionMemberViolation(Decl\TypeNode $part, Node $owner, array &$seen, TypeDeclarationScope $scope): ?string
    {
        $name = strtolower($part->name());
        if (isset(self::STANDALONE[$name])) {
            return self::STANDALONE[$name];
        }
        $atomic = self::atomicViolation(type: $part, owner: $owner, scope: $scope);
        if ($atomic !== null) {
            return $atomic;
        }
        $name = self::canonicalName(raw: $part->name(), scope: $scope);
        if (isset($seen[$name])) {
            return 'Duplicate type ' . self::shown($name) . ' is redundant';
        }
        $seen[$name] = true;

        return null;
    }

    /** A canonical name as Zend's messages print it: a class named as a type keyword without its `\`. */
    private static function shown(string $name): string
    {
        return ltrim($name, '\\');
    }

    /** @param list<string> $members */
    private static function shownIntersection(array $members): string
    {
        return implode('&', array_map(self::shown(...), $members));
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
                return 'Type ' . self::shown($member) . '|object contains both object and a class type, which is redundant';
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
            return 'Type (' . self::shownIntersection($intersections[0]) . ')|object contains both object and a class type, which is redundant';
        }
        foreach ($intersections as $members) {
            $budget?->checkpoint($span);
            foreach ($members as $member) {
                $budget?->checkpoint($span);
                if (isset($seen[$member])) {
                    return 'Type is redundant as it is more restrictive than type ' . self::shown($member);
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
                $shown = self::shownIntersection($members);

                return "Type {$shown} is redundant with type {$shown}";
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
                    return 'Type ' . self::shownIntersection($intersections[$j]) . ' is redundant as it is more restrictive than type ' . self::shownIntersection($members);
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

    private static function intersectionViolation(Decl\TypeNode $type, TypeDeclarationScope $scope): ?string
    {
        $seen = [];
        foreach ($type->parts() as $part) {
            $scope->context->budget?->checkpoint($type->span());
            if (!$part instanceof Decl\TypeNode) {
                return null;
            }
            $violation = self::intersectionMemberViolation(part: $part, seen: $seen, scope: $scope);
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /** @param array<string, true> $seen */
    private static function intersectionMemberViolation(
        Decl\TypeNode $part,
        array &$seen,
        TypeDeclarationScope $scope,
    ): ?string {
        $raw = $part->name();
        $violation = self::nameViolation(raw: $raw, scope: $scope);
        if ($violation !== null) {
            return $violation;
        }
        $name = self::canonicalName(raw: $raw, scope: $scope);
        $forbidden = self::forbiddenInIntersection(raw: $raw, name: $name);
        if ($forbidden !== null) {
            return "Type {$forbidden} cannot be part of an intersection type";
        }
        if (isset($seen[$name])) {
            return 'Duplicate type ' . self::shown($name) . ' is redundant';
        }
        $seen[$name] = true;

        return null;
    }

    /**
     * What an intersection refuses, as Zend's message prints it: a built-in
     * type, or `self` and `parent` as written where they stay unresolved
     * (PHP 8.4, or a scope PHP 8.5 does not know). Under 8.4,
     * `namespace\static` is a class. A fully qualified `\self` never gets
     * here: nameViolation() refuses it.
     */
    private static function forbiddenInIntersection(string $raw, string $name): ?string
    {
        $prefix = ClassNameRules::prefixLength($raw);
        if ($prefix === 0 && (isset(self::BUILTIN[$name]) || $name === 'static')) {
            return $name;
        }

        return $name === 'self' || $name === 'parent' ? substr($raw, $prefix) : null;
    }

    /**
     * Built-in and relative names are not class imports. Class identity is
     * lexical, never runtime-resolved. `namespace\self` is `self`; under
     * 8.4, `namespace\static` is the class `static`, unresolved, as Zend
     * names it (zend_compile_single_typename()). A class named as a type
     * keyword keeps a `\` (KEYWORDS). A fully qualified `\self` never gets
     * here: nameViolation() refuses it.
     */
    private static function canonicalName(string $raw, TypeDeclarationScope $scope): string
    {
        $prefix = ClassNameRules::prefixLength($raw);
        $lower = strtolower(substr($raw, $prefix));
        if (isset(self::RELATIVE[$lower])) {
            return $prefix === 0 || $lower !== 'static' ? self::relativeName(name: $lower, scope: $scope) : '\\static';
        }
        if ($prefix === 0 && isset(self::BUILTIN[$lower])) {
            return $lower;
        }
        $class = $scope->names === null ? $lower : strtolower($scope->names->className($raw));

        return isset(self::KEYWORDS[$class]) ? '\\' . $class : $class;
    }

    /** PHP 8.4 compares self and parent by name: the type checker knows no class for them there. */
    private static function relativeName(string $name, TypeDeclarationScope $scope): string
    {
        return strtolower(match ($name) {
            'self' => $scope->relativeNames[0] ?? $name,
            'parent' => $scope->relativeNames[1] ?? $name,
            default => $name,
        });
    }

    /** @return list<string> */
    private static function normalizedMembers(Decl\TypeNode $intersection, TypeDeclarationScope $scope, ?ResourceBudget $budget): array
    {
        $members = [];
        foreach ($intersection->parts() as $part) {
            $budget?->checkpoint($intersection->span());
            if ($part instanceof Decl\TypeNode) {
                $members[] = self::canonicalName(raw: $part->name(), scope: $scope);
            }
        }
        sort($members);

        return $members;
    }
}
