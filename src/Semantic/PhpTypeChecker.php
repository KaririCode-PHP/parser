<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\AttributeNode;
use KaririCode\Parser\AST\Decl\ClassConstantNode;
use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\Decl\EnumCaseNode;
use KaririCode\Parser\AST\Decl\EnumNode;
use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Decl\InterfaceNode;
use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Decl\NamespaceNode;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Decl\PropertyHookNode;
use KaririCode\Parser\AST\Decl\PropertyNode;
use KaririCode\Parser\AST\Decl\TraitNode;
use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Decl\UseNode;
use KaririCode\Parser\AST\Expr\ArrowFunctionNode;
use KaririCode\Parser\AST\Expr\ClosureNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\MatchNode;
use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\NewNode;
use KaririCode\Parser\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;
use KaririCode\Parser\AST\Expr\YieldNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\BreakNode;
use KaririCode\Parser\AST\Stmt\CatchNode;
use KaririCode\Parser\AST\Stmt\ConstNode;
use KaririCode\Parser\AST\Stmt\ContinueNode;
use KaririCode\Parser\AST\Stmt\DeclareNode;
use KaririCode\Parser\AST\Stmt\DoWhileNode;
use KaririCode\Parser\AST\Stmt\FinallyNode;
use KaririCode\Parser\AST\Stmt\ForEachNode;
use KaririCode\Parser\AST\Stmt\ForStmtNode;
use KaririCode\Parser\AST\Stmt\GotoNode;
use KaririCode\Parser\AST\Stmt\LabelNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\AST\Stmt\SwitchNode;
use KaririCode\Parser\AST\Stmt\WhileNode;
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
 * closure, callable and cast restrictions, local declaration, type,
 * script-structure, control-flow and built-in attribute rules, and links
 * classes as Zend does while it compiles the file (CompileTimeLinker, ADR-018).
 *
 * Preconditions: the tree comes from PhpParser; the symbol table is not
 * consulted: the class hierarchy is the linker's, as Zend knows it while
 * it compiles.
 *
 * Thread-safety: not thread-safe; it keeps the class-likes of the tree it
 * checks, and the internal classes it decoded for the next trees.
 *
 * Side effects: reports diagnostics 9810–9829 and the deprecations of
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
    private const int ATTRIBUTE_CANDIDATE = 8;
    private const int GOTO_CANDIDATE = 16;
    private const int ALL_FEATURES = self::OVERRIDE_CANDIDATE | self::PARTIAL_APPLICATION | self::NO_DISCARD_CANDIDATE;

    private const int KIND_CLASS_LIKE = 1;
    private const int KIND_CALLABLE = 2;
    private const int KIND_MEMBER = 3;
    private const int KIND_FLOW = 4;
    private const int KIND_LEAF = 5;

    /**
     * @var array<class-string, int> O(1) dispatch categories; every concrete AST node in src/AST/ is final,
     *                               making exact class-string lookup equivalent to instanceof.
     */
    private const array DISPATCH = [
        ClassNode::class => self::KIND_CLASS_LIKE,
        InterfaceNode::class => self::KIND_CLASS_LIKE,
        TraitNode::class => self::KIND_CLASS_LIKE,
        EnumNode::class => self::KIND_CLASS_LIKE,
        FunctionNode::class => self::KIND_CALLABLE,
        MethodNode::class => self::KIND_CALLABLE,
        ClosureNode::class => self::KIND_CALLABLE,
        ArrowFunctionNode::class => self::KIND_CALLABLE,
        PropertyHookNode::class => self::KIND_CALLABLE,
        PropertyNode::class => self::KIND_MEMBER,
        ParamNode::class => self::KIND_MEMBER,
        ClassConstantNode::class => self::KIND_MEMBER,
        EnumCaseNode::class => self::KIND_MEMBER,
        ConstNode::class => self::KIND_MEMBER,
        ReturnNode::class => self::KIND_FLOW,
        YieldNode::class => self::KIND_FLOW,
        BreakNode::class => self::KIND_FLOW,
        ContinueNode::class => self::KIND_FLOW,
        SwitchNode::class => self::KIND_FLOW,
        MatchNode::class => self::KIND_FLOW,
        WhileNode::class => self::KIND_FLOW,
        DoWhileNode::class => self::KIND_FLOW,
        ForStmtNode::class => self::KIND_FLOW,
        ForEachNode::class => self::KIND_FLOW,
        FinallyNode::class => self::KIND_FLOW,
        FunctionCallNode::class => self::KIND_LEAF,
        MethodCallNode::class => self::KIND_LEAF,
        StaticCallNode::class => self::KIND_LEAF,
        NewNode::class => self::KIND_LEAF,
        AttributeNode::class => self::KIND_LEAF,
        CatchNode::class => self::KIND_LEAF,
        DeclareNode::class => self::KIND_LEAF,
        NamespaceNode::class => self::KIND_LEAF,
        UseNode::class => self::KIND_LEAF,
        LiteralNode::class => self::KIND_LEAF,
        PartialApplicationNode::class => self::KIND_LEAF,
        GotoNode::class => self::KIND_LEAF,
        LabelNode::class => self::KIND_LEAF,
    ];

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

    /** @var array<string, int> */
    private array $dispatch = self::DISPATCH;

    private ?SemanticContext $context = null;
    private PhpVersion $version = PhpVersion::Php84;
    private int $classFlags = 0;
    private bool $inHook = false;
    private ?\KaririCode\Parser\Semantic\Inheritance\NameScope $typeNames = null;
    private int $classScope = TypeDeclarationRules::SCOPE_NONE;
    /** @var array{?string, ?string} */
    private array $relativeNames = [null, null];
    private int $returnKind = ControlFlowRules::RETURN_NORMAL;
    private int $loopDepth = 0;
    private int $finallyLoopDepth = -1;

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
        $this->resetState($context);

        try {
            ScriptStructureRules::checkRoot(ast: $ast, version: $context->targetVersion, bag: $bag, budget: $context->budget);
            $features = $this->visit(node: $ast, bag: $bag, depth: 0, budget: $context->budget);
            if (($features & self::GOTO_CANDIDATE) !== 0) {
                ControlFlowRules::checkGotos(ast: $ast, bag: $bag, budget: $context->budget);
            }
            if (($features & self::ATTRIBUTE_CANDIDATE) !== 0) {
                BuiltinAttributeRules::check(
                    ast: $ast,
                    bag: $bag,
                    context: $context,
                    deferPhp84PropertyOverride: true,
                );
            }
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
        } finally {
            $this->resetState(null);
        }
    }

    private function resetState(?SemanticContext $context): void
    {
        $this->classLikes       = [];
        $this->context          = $context;
        $this->version          = $context === null ? PhpVersion::Php84 : $context->targetVersion;
        $this->classFlags       = 0;
        $this->inHook           = false;
        $this->typeNames        = null;
        $this->classScope       = TypeDeclarationRules::SCOPE_NONE;
        $this->relativeNames    = [null, null];
        $this->returnKind       = ControlFlowRules::RETURN_NORMAL;
        $this->loopDepth        = 0;
        $this->finallyLoopDepth = -1;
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

    private function visit(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $budget?->checkpoint($node->span());
        $kind = $this->dispatch[$node::class] ?? 0;
        if ($kind === 0) {
            return $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }

        return match ($kind) {
            self::KIND_CLASS_LIKE => $this->visitClassLike(node: $node, bag: $bag, depth: $depth, budget: $budget),
            self::KIND_CALLABLE => $this->visitCallable(node: $node, bag: $bag, depth: $depth, budget: $budget),
            self::KIND_MEMBER => $this->visitMember(node: $node, bag: $bag, depth: $depth, budget: $budget),
            self::KIND_FLOW => $this->visitFlow(node: $node, bag: $bag, depth: $depth, budget: $budget),
            default => $this->visitLeaf(node: $node, bag: $bag, depth: $depth, budget: $budget),
        };
    }

    private function visitChildren(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $features = $budget !== null ? self::ALL_FEATURES : 0;
        $nextDepth = $depth + 1;
        foreach (CompiledChildren::of($node) as $child) {
            $features |= $this->visit(node: $child, bag: $bag, depth: $nextDepth, budget: $budget);
        }

        return $features;
    }

    private function visitClassLike(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($node instanceof ClassNode || $node instanceof InterfaceNode || $node instanceof TraitNode || $node instanceof EnumNode);
        $this->classLikes[] = $node;
        LocalDeclarationRules::checkOwner(node: $node, flags: $this->classFlags, version: $this->version, bag: $bag);

        $features = $node->attributeGroups() !== [] ? self::ATTRIBUTE_CANDIDATE : 0;
        $prevFlags = $this->classFlags;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;

        $this->classFlags = ($node instanceof InterfaceNode ? LocalDeclarationRules::IN_INTERFACE : 0)
            | ($node instanceof ClassNode && $node->isReadonly() ? LocalDeclarationRules::IN_READONLY_CLASS : 0);
        $this->classScope = TypeDeclarationRules::classScope($node);
        $this->relativeNames = $this->knownRelativeNames($node);

        $features |= $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);

        $this->classFlags = $prevFlags;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;

        return $features;
    }

    private function visitCallable(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($this->context !== null);
        $inInterface = ($this->classFlags & LocalDeclarationRules::IN_INTERFACE) !== 0;
        FinalPromotionRules::checkOwner(node: $node, inInterface: $inInterface, bag: $bag);
        LocalDeclarationRules::checkOwner(node: $node, flags: $this->classFlags, version: $this->version, bag: $bag);
        if ($node instanceof ArrowFunctionNode) {
            ControlFlowRules::checkArrowReturn(node: $node, bag: $bag);
        }

        $features = self::callableAttributes($node);
        $prevFlags = $this->classFlags;
        $prevHook = $this->inHook;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;
        $prevReturn = $this->returnKind;
        $prevLoop = $this->loopDepth;
        $prevFinally = $this->finallyLoopDepth;

        if ($node instanceof PropertyHookNode) {
            $this->classFlags &= ~LocalDeclarationRules::IN_INTERFACE;
            $this->inHook = true;
        }
        $this->enterCallableTypeScope($node);
        $this->checkDeclarationType(node: $node, bag: $bag);
        $this->returnKind = ControlFlowRules::returnKind(node: $node, inherited: $prevReturn);
        $this->loopDepth = 0;
        $this->finallyLoopDepth = -1;

        $features |= $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);

        $this->classFlags = $prevFlags;
        $this->inHook = $prevHook;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;
        $this->returnKind = $prevReturn;
        $this->loopDepth = $prevLoop;
        $this->finallyLoopDepth = $prevFinally;

        return $features;
    }

    /** @return array{?string, ?string} */
    private function knownRelativeNames(ClassNode|InterfaceNode|TraitNode|EnumNode $node): array
    {
        if ($this->version === PhpVersion::Php84 || $node instanceof TraitNode || $node->name() === '') {
            return [null, null];
        }
        $self = \strtolower($this->typeNames?->declared($node->name()) ?? $node->name());
        $parent = $node instanceof ClassNode ? $node->extends_() : null;
        $parentName = $parent instanceof NameNode
            ? \strtolower($this->typeNames?->className($parent->name()) ?? \ltrim($parent->name(), '\\'))
            : null;

        return [$self, $parentName];
    }

    private function enterCallableTypeScope(Node $node): void
    {
        if ($node instanceof ClosureNode || $node instanceof ArrowFunctionNode) {
            // Zend allows rebinding: no concrete self/parent is known here.
            $this->classScope = TypeDeclarationRules::SCOPE_CLASS_WITH_PARENT;
            $this->relativeNames = [null, null];

            return;
        }
        if ($node instanceof FunctionNode) {
            $this->classScope = TypeDeclarationRules::SCOPE_NONE;
            $this->relativeNames = [null, null];
        }
    }

    private function checkDeclarationType(Node $node, DiagnosticBag $bag): void
    {
        \assert($this->context !== null);
        TypeDeclarationRules::checkOwner(
            node: $node,
            bag: $bag,
            scope: new TypeDeclarationScope(
                classScope: $this->classScope,
                context: $this->context,
                names: $this->typeNames,
                relativeNames: $this->relativeNames,
            ),
        );
    }

    private static function callableAttributes(Node $node): int
    {
        $hasAttrs = ($node instanceof FunctionNode || $node instanceof MethodNode)
            ? $node->attributeGroups() !== []
            : $node->syntaxAttributeGroups() !== [];

        return $hasAttrs ? (self::NO_DISCARD_CANDIDATE | self::ATTRIBUTE_CANDIDATE) : 0;
    }

    private function visitMember(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($this->context !== null);
        $prevScope = $this->classScope;

        if ($node instanceof ConstNode) {
            // Top-level code has no scope Zend knows (zend_is_scope_known()):
            // a constant and its attributes are checked as in a closure.
            $this->classScope = TypeDeclarationRules::SCOPE_CLASS_WITH_PARENT;
        }

        ConstantExpressionRules::checkOwner(node: $node, classScope: $this->classScope, bag: $bag, budget: $budget);
        LocalDeclarationRules::checkOwner(node: $node, flags: $this->classFlags, version: $this->version, bag: $bag);
        $this->checkDeclarationType(node: $node, bag: $bag);

        if ($node instanceof PropertyNode || $node instanceof ParamNode) {
            $this->checkHooks(owner: $node, inInterface: ($this->classFlags & LocalDeclarationRules::IN_INTERFACE) !== 0, bag: $bag);
        }

        $features = self::memberAttributes($node) | $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
        $this->classScope = $prevScope;

        return $features;
    }

    private static function memberAttributes(Node $node): int
    {
        \assert($node instanceof PropertyNode || $node instanceof ParamNode || $node instanceof ClassConstantNode || $node instanceof EnumCaseNode || $node instanceof ConstNode);
        if ($node->attributeGroups() === []) {
            return 0;
        }

        return ($node instanceof ClassConstantNode || $node instanceof EnumCaseNode)
            ? (self::OVERRIDE_CANDIDATE | self::ATTRIBUTE_CANDIDATE)
            : self::ATTRIBUTE_CANDIDATE;
    }

    private function visitFlow(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        if ($node instanceof BreakNode || $node instanceof ContinueNode) {
            ControlFlowRules::checkJump(node: $node, loopDepth: $this->loopDepth, finallyLoopDepth: $this->finallyLoopDepth, bag: $bag);

            return $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }
        ControlFlowRules::checkControl(node: $node, returnKind: $this->returnKind, bag: $bag);

        if ($node instanceof FinallyNode) {
            $prevFinally = $this->finallyLoopDepth;
            $this->finallyLoopDepth = 0;
            $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
            $this->finallyLoopDepth = $prevFinally;

            return $features;
        }
        if (ControlFlowRules::isLoopOrSwitch($node)) {
            $prevLoop = $this->loopDepth;
            $prevFinally = $this->finallyLoopDepth;
            ++$this->loopDepth;
            $this->finallyLoopDepth = $prevFinally >= 0 ? $prevFinally + 1 : -1;
            $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
            $this->loopDepth = $prevLoop;
            $this->finallyLoopDepth = $prevFinally;

            return $features;
        }

        return $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
    }

    private function visitLeaf(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        if ($node instanceof LiteralNode) {
            return $this->visitLiteral(node: $node, bag: $bag, budget: $budget);
        }
        if ($node instanceof NamespaceNode) {
            return $this->visitNamespace(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }
        if ($node instanceof UseNode) {
            ($this->typeNames ??= new \KaririCode\Parser\Semantic\Inheritance\NameScope())->import($node);

            return $budget !== null ? self::ALL_FEATURES : 0;
        }
        $features = 0;
        if ($node instanceof GotoNode || $node instanceof LabelNode) {
            $features = self::GOTO_CANDIDATE;
        } elseif ($node instanceof PartialApplicationNode) {
            $features = self::PARTIAL_APPLICATION;
        } else {
            $this->checkDeclarationLeaf(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }

        return $features | $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
    }

    private function checkDeclarationLeaf(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): void
    {
        if ($node instanceof DeclareNode) {
            if ($depth > 1) {
                ScriptStructureRules::checkNestedDeclare(declare: $node, bag: $bag);
            }

            return;
        }
        if ($node instanceof AttributeNode) {
            ConstantExpressionRules::checkOwner(node: $node, classScope: $this->classScope, bag: $bag, budget: $budget);
        }
        LocalDeclarationRules::checkOwner(node: $node, flags: $this->classFlags, version: $this->version, bag: $bag);
    }

    private function visitNamespace(NamespaceNode $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        if ($node->attribute('bracedNamespace') === true || $node->statements() !== []) {
            $prevNames = $this->typeNames;
            $this->typeNames = new \KaririCode\Parser\Semantic\Inheritance\NameScope($node->name() ?? '');
            $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
            $this->typeNames = $prevNames;

            return $features;
        }
        $this->typeNames = new \KaririCode\Parser\Semantic\Inheritance\NameScope($node->name() ?? '');

        return $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
    }

    private function visitLiteral(LiteralNode $node, DiagnosticBag $bag, ?ResourceBudget $budget): int
    {
        if (!$this->inHook && $node->literalKind() === TokenKind::MagicProperty) {
            $bag->warning(
                code: DiagnosticCode::MAGIC_PROPERTY_OUTSIDE,
                pass: PassKind::TypeCheck,
                message: '__PROPERTY__ outside a property hook evaluates to an empty string',
                span: $node->span(),
            );
        }

        return $budget !== null ? self::ALL_FEATURES : 0;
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
     * Contravariance as far as built-in types decide it: an untyped set
     * parameter needs an untyped property and the reverse, `mixed` included
     * (Zend's set_value_parameter_type_variance tests); with both typed,
     * false only when both are built-in and some member of the property
     * type is provably not accepted.
     */
    private static function acceptsAll(?Node $paramType, ?Node $propertyType): bool
    {
        if (!$paramType instanceof TypeNode || !$propertyType instanceof TypeNode) {
            return !$paramType instanceof TypeNode && !$propertyType instanceof TypeNode;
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

            // A qualified built-in name is not one: "must be unqualified".
            $name = strtolower($part->name());

            if (!\in_array(needle: $name, haystack: self::BUILTIN, strict: true)) {
                return null;
            }

            $names[] = $name;
        }

        return $names;
    }
}
