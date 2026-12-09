<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\ClassConstantNode;
use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\EnumCaseNode;
use KaririCode\Parser\AST\Decl\EnumNode;
use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Decl\PropertyHookNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\AST\Decl\TraitNode;
use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Contract\VersionAwareTypeChecker;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\Inheritance\CompileTimeLinker;
use KaririCode\Parser\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\ValueObject\SemanticContext;

// ── PHP Type Checker — property hook rules ───────────────────────────
//
// SPEC-002 §4. Every rule mirrors a compile-time check of PHP 8.4 and was
// verified against the php 8.4.12 binary (messages quoted per rule):
//   9811 "Hooked properties cannot be readonly"
//   9810 "Get hook of backed property … with set hook may not return by
//        reference" — virtual properties may combine &get and set
//   9814 "Non-abstract property hook must have a body" — decided by the
//        PROPERTY's abstract modifier or an interface, not by the class
//   9812 "Type of parameter … must be compatible with property type" —
//        reported only when provable without class hierarchy data
//   9813 __PROPERTY__ outside a hook evaluates to "" — a Warning, since
//        PHP accepts it

/**
 * Pass 4: applies the compile-time rules PHP 8.4 enforces on property
 * hooks — no hooks on readonly properties, a body for every hook that may
 * not be abstract, a set parameter that accepts the property type, no
 * by-reference get beside a set on a backed property — and warns about
 * __PROPERTY__ outside a hook. Checks PHP 8.5 constant-expression
 * closure, callable and cast restrictions, and links classes as Zend
 * does while it compiles the file (CompileTimeLinker, ADR-018).
 *
 * Preconditions: the tree comes from PhpParser; the symbol table is not
 * consulted: the class hierarchy is the linker's, as Zend knows it while
 * it compiles.
 *
 * Thread-safety: not thread-safe; it keeps the class-likes of the tree it
 * checks, and the internal classes it decoded for the next trees.
 *
 * Side effects: reports diagnostics 9810–9819, 9821–9825 and the deprecations of
 * class linking (9630) to the bag.
 *
 * Example:
 *
 *     $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);
 *
 * References: SPEC-002 §4; messages checked against the php 8.4.12 binary
 * (tests/Integration/PropertyHookRulesTest). ARFA 1.3 P1: the tree is read,
 * never changed.
 *
 * @api
 */
final class PhpTypeChecker implements VersionAwareTypeChecker
{
    private const int OVERRIDE_CANDIDATE = 1;
    private const int PARTIAL_APPLICATION = 2;
    private const int NO_DISCARD_CANDIDATE = 4;
    private const int ALL_FEATURES = self::OVERRIDE_CANDIDATE | self::PARTIAL_APPLICATION | self::NO_DISCARD_CANDIDATE;

    /** Built-in types whose subtype relation needs no symbol table. */
    private const array BUILTIN = [
        'int', 'float', 'string', 'bool', 'array', 'iterable', 'object', 'mixed',
        'null', 'true', 'false', 'callable', 'void', 'never',
    ];

    /**
     * The class-likes the walk meets, which CompileTimeLinker checks (ADR-018).
     *
     * @var list<ClassNode|InterfaceNode|TraitNode|EnumNode>
     */
    private array $classLikes = [];

    /** @var array<string, InternalClasses> the internal classes of each target version, decoded as the trees need them */
    private array $internals = [];

    #[\Override]
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, ?ResourceBudget $budget = null): void
    {
        $this->checkForVersion(ast: $ast, symbols: $symbols, bag: $bag, context: new SemanticContext(budget: $budget));
    }

    #[\Override]
    public function checkForVersion(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, SemanticContext $context): void
    {
        // With a resource budget, every original traversal and checkpoint
        // must execute. Otherwise discover possible features during visit().
        $this->classLikes = [];
        $features         = $this->visit(node: $ast, bag: $bag, context: [false, false, false], budget: $context->budget);
        if (($features & self::OVERRIDE_CANDIDATE) !== 0) {
            OverrideConstantRules::check(ast: $ast, bag: $bag, context: $context);
        }
        if ($context->targetVersion === PhpVersion::Php86 && ($features & self::PARTIAL_APPLICATION) !== 0) {
            PartialSignatureRules::check(ast: $ast, bag: $bag, budget: $context->budget);
        }
        if ($context->targetVersion !== PhpVersion::Php84 && ($features & self::NO_DISCARD_CANDIDATE) !== 0) {
            NoDiscardRules::check(ast: $ast, bag: $bag, budget: $context->budget);
        }
        $classLikes = $this->takeClassLikes();

        if ($classLikes !== []) {
            $internals = $this->internals[$context->targetVersion->name] ??= new InternalClasses($context->targetVersion);
            (new CompileTimeLinker(internals: $internals, bag: $bag, context: $context))->link(ast: $ast, classLikes: $classLikes);
        }
    }

    /**
     * The class-likes visit() met, in the order of the walk; the list is
     * emptied for the next tree.
     *
     * @return list<ClassNode|InterfaceNode|TraitNode|EnumNode>
     */
    private function takeClassLikes(): array
    {
        $classLikes       = $this->classLikes;
        $this->classLikes = [];

        return $classLikes;
    }

    /** @param array{bool, bool, bool} $context interface, hook and never-return flags */
    private function visit(Node $node, DiagnosticBag $bag, array $context, ?ResourceBudget $budget): int
    {
        $features = $this->featuresOf(node: $node, budget: $budget);

        [$inInterface, $inHook, $inNever] = $context;
        $budget?->checkpoint($node->span());
        ConstantExpressionRules::checkOwner(node: $node, bag: $bag, budget: $budget);
        FinalPromotionRules::checkOwner(node: $node, inInterface: $inInterface, bag: $bag);
        LocalDeclarationRules::checkOwner(node: $node, inNever: $inNever, bag: $bag);

        if ($node instanceof PropertyNode || $node instanceof ParamNode) {
            $this->checkHooks(owner: $node, inInterface: $inInterface, bag: $bag);
        } elseif (!$inHook && $node instanceof LiteralNode && $node->literalKind() === TokenKind::MagicProperty) {
            $bag->warning(
                code: DiagnosticCode::MAGIC_PROPERTY_OUTSIDE,
                pass: PassKind::TypeCheck,
                message: '__PROPERTY__ outside a property hook evaluates to an empty string',
                span: $node->span(),
            );
        }

        $childInInterface = $node instanceof InterfaceNode || ($inInterface && !$node instanceof PropertyHookNode);
        $childInHook      = $inHook || $node instanceof PropertyHookNode;
        $childInNever     = LocalDeclarationRules::neverScope(node: $node, inherited: $inNever);

        foreach (CompiledChildren::of($node) as $child) {
            $features |= $this->visit(node: $child, bag: $bag, context: [$childInInterface, $childInHook, $childInNever], budget: $budget);
        }

        return $features;
    }

    /**
     * Deliberately over-approximate: an attribute may be an imported alias.
     * Only absence of a candidate proves the corresponding pass is empty.
     * Notes the class-likes on the way, for the compile-time linker.
     */
    private function featuresOf(Node $node, ?ResourceBudget $budget): int
    {
        if ($node instanceof ClassNode || $node instanceof InterfaceNode || $node instanceof TraitNode || $node instanceof EnumNode) {
            $this->classLikes[] = $node;
        }

        if ($budget !== null) {
            return self::ALL_FEATURES;
        }

        $features = self::noDiscardFeature($node);

        if ($node instanceof ClassConstantNode || $node instanceof EnumCaseNode) {
            return $features | ($node->attributeGroups() !== [] ? self::OVERRIDE_CANDIDATE : 0);
        }

        return $features | ($node instanceof PartialApplicationNode ? self::PARTIAL_APPLICATION : 0);
    }

    /** NO_DISCARD_CANDIDATE over the exact attribute sources of NoDiscardRules::groups(), over-approximated. */
    private static function noDiscardFeature(Node $node): int
    {
        if ($node instanceof FunctionNode || $node instanceof MethodNode) {
            return $node->attributeGroups() !== [] ? self::NO_DISCARD_CANDIDATE : 0;
        }

        return $node->syntaxAttributeGroups() !== [] ? self::NO_DISCARD_CANDIDATE : 0;
    }

    /**
     * The rules of PHP 8.4 for a hooked property or promoted parameter:
     * not readonly, a body for every hook unless abstract is allowed, a set
     * parameter that accepts the property type, no by-reference get beside
     * a set on a backed property.
     */
    private function checkHooks(PropertyNode|ParamNode $owner, bool $inInterface, DiagnosticBag $bag): void
    {
        $hooks = $owner->hooks();

        if ($hooks === []) {
            return;
        }

        $name = $owner->name();
        $span = $owner->span();

        if ($owner->isReadonly()) {
            $bag->error(code: DiagnosticCode::READONLY_WITH_HOOK, pass: PassKind::TypeCheck, message: "Hooked property '\${$name}' cannot be readonly", span: $span);
        }

        $abstractAllowed = $owner instanceof PropertyNode && ($owner->isAbstract() || $inInterface);

        foreach ($hooks as $hook) {
            $this->checkHook(hook: $hook, owner: $owner, abstractAllowed: $abstractAllowed, bag: $bag);
        }

        $kinds = array_map(static fn(PropertyHookNode $hook): PropertyHookKind => $hook->hookKind(), $hooks);

        if (\in_array(needle: PropertyHookKind::GetByRef, haystack: $kinds, strict: true) && \in_array(needle: PropertyHookKind::Set, haystack: $kinds, strict: true) && !PropertyNode::hooksAreVirtual($hooks, $name)) {
            $bag->error(
                code: DiagnosticCode::GET_BY_REF_WITH_SET,
                pass: PassKind::TypeCheck,
                message: "Get hook of backed property '\${$name}' with set hook may not return by reference",
                span: $span,
            );
        }
    }

    private function checkHook(PropertyHookNode $hook, PropertyNode|ParamNode $owner, bool $abstractAllowed, DiagnosticBag $bag): void
    {
        $name = $owner->name();

        if ($hook->isAbstract() && !$abstractAllowed) {
            $bag->error(
                code: DiagnosticCode::ABSTRACT_HOOK_IN_CONCRETE,
                pass: PassKind::TypeCheck,
                message: "Non-abstract property hook of '\${$name}' must have a body",
                span: $hook->span(),
            );
        }

        $param = $hook->param();

        if ($hook->hookKind() === PropertyHookKind::Set && $param !== null && !self::acceptsAll($param->type(), $owner->type())) {
            $bag->error(
                code: DiagnosticCode::SET_PARAM_NOT_CONTRAVARIANT,
                pass: PassKind::TypeCheck,
                message: "Type of parameter \${$param->name()} of set hook for '\${$name}' must be compatible with the property type",
                span: $param->span(),
            );
        }
    }

    /**
     * Conservative contravariance: false only when BOTH types are built-in
     * and some member of the property type is provably not accepted.
     */
    private static function acceptsAll(?Node $paramType, ?Node $propertyType): bool
    {
        if (!$paramType instanceof TypeNode || !$propertyType instanceof TypeNode) {
            return true;
        }

        $accepted = self::members($paramType);
        $required = self::members($propertyType);

        if ($accepted === null || $required === null || \in_array(needle: 'mixed', haystack: $accepted, strict: true)) {
            return true;
        }

        foreach ($required as $type) {
            $ok = \in_array(needle: $type, haystack: $accepted, strict: true)
                || ($type === 'array' && \in_array(needle: 'iterable', haystack: $accepted, strict: true))
                || (($type === 'true' || $type === 'false') && \in_array(needle: 'bool', haystack: $accepted, strict: true));

            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string>|null built-in member names, null if any is a class */
    private static function members(TypeNode $type): ?array
    {
        $parts = $type->parts() === [] ? [$type] : $type->parts();
        $names = $type->isNullable() ? ['null'] : [];

        foreach ($parts as $part) {
            if (!$part instanceof TypeNode || $part->parts() !== []) {
                return null;
            }

            $name = strtolower(ltrim($part->name(), '\\'));

            if (!\in_array(needle: $name, haystack: self::BUILTIN, strict: true)) {
                return null;
            }

            $names[] = $name;
        }

        return $names;
    }
}
