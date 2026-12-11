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
use KaririCode\Parser\AST\Decl\TraitUseNode;
use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Decl\UseNode;
use KaririCode\Parser\AST\Expr\ArrowFunctionNode;
use KaririCode\Parser\AST\Expr\BinaryNode;
use KaririCode\Parser\AST\Expr\ClassConstAccessNode;
use KaririCode\Parser\AST\Expr\ClosureNode;
use KaririCode\Parser\AST\Expr\CoalesceNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Expr\MatchNode;
use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\NewNode;
use KaririCode\Parser\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;
use KaririCode\Parser\AST\Expr\TernaryNode;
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
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Parser\Pratt\ConstantTruth;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Semantic\Inheritance\CompileTimeLinker;
use KaririCode\Parser\Semantic\Inheritance\Declaration;
use KaririCode\Parser\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\ValueObject\SemanticContext;

// ── PHP Type Checker — property hook rules ───────────────────────────
//
// SPEC-002 §4. A property, declared or promoted, is checked in Zend's
// order as the walk reaches it, each hook before and after the walk of its
// body (PropertyDeclarationRules, zend_compile_property_hooks() of PHP 8.4
// to 8.6, with Zend's messages); the set parameter's type where only the
// class hierarchy decides it is CompileTimeLinker's, and so is a hooked
// property of a class with a parent (9810 among them), checked as Zend
// links the class. __PROPERTY__ outside a hook evaluates to "" (9813, a
// Warning, since PHP accepts it).

/**
 * Pass 4: applies the compile-time rules PHP 8.4 enforces on property
 * hooks — no hooks on readonly properties, a body for every hook that may
 * not be abstract, a set parameter that accepts the property type, no
 * by-reference get beside a set on a backed property — and warns about
 * __PROPERTY__ outside a hook. Checks PHP 8.5 constant-expression
 * closure, callable and cast restrictions, local declaration, type,
 * script-structure, control-flow and built-in attribute rules, the class
 * names Zend resolves (ClassNameRules), and links classes as Zend does
 * while it compiles the file (CompileTimeLinker, ADR-018).
 *
 * Preconditions: the tree comes from PhpParser; the symbol table is not
 * consulted: the class hierarchy is the linker's, as Zend knows it while
 * it compiles.
 *
 * Thread-safety: not thread-safe; it keeps the class-likes of the tree it
 * checks, and the internal classes it decoded for the next trees.
 *
 * Side effects: reports diagnostics 9810–9831 and the deprecations of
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
    private const int KIND_FOLD = 6;
    private const int KIND_BINARY = 7;

    /** The walk is in an initializer: ConstantExpressionRules checks its class names, and Zend drops the branches it folds. */
    private const int FOLD_INITIALIZER = 1;

    /** The walk is in a branch Zend drops where it evaluates the expression as a constant: no class name is reported there. */
    private const int FOLD_DROPPED = 2;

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
        TernaryNode::class => self::KIND_FOLD,
        CoalesceNode::class => self::KIND_FOLD,
        ClassConstAccessNode::class => self::KIND_LEAF,
        TraitUseNode::class => self::KIND_LEAF,
        BinaryNode::class => self::KIND_BINARY,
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
    /** @var array{string, string}|null Property and hook currently being compiled. */
    private ?array $activeHook = null;
    private ?ClassConstAccessNode $hookReceiver = null;
    private ?\KaririCode\Parser\Semantic\Inheritance\NameScope $typeNames = null;
    /** The class-like being checked, as Zend names it in messages. */
    private string $className = '';

    /**
     * Whether the class-like has no parent: Zend checks its hooked
     * properties as it compiles them. visitClassLike() sets it before it
     * visits a member, the only reader.
     */
    private bool $parentless = true;
    /** File code can inherit the scope of an include. Named functions cannot. */
    private bool $inCallable = false;
    private int $classScope = TypeDeclarationRules::SCOPE_NONE;
    /** @var array{?string, ?string} */
    private array $relativeNames = [null, null];
    private int $returnKind = ControlFlowRules::RETURN_NORMAL;
    private int $loopDepth = 0;
    private int $finallyLoopDepth = -1;

    /** FOLD_ bits: where the walk is with regard to Zend's constant evaluation (ConstantFolding). */
    private int $fold = 0;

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
            $features = $this->visitRoot(ast: $ast, bag: $bag, budget: $context->budget);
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
        $this->activeHook       = null;
        $this->hookReceiver     = null;
        $this->typeNames        = null;
        $this->className        = '';
        $this->inCallable       = false;
        $this->classScope       = TypeDeclarationRules::SCOPE_NONE;
        $this->relativeNames    = [null, null];
        $this->returnKind       = ControlFlowRules::RETURN_NORMAL;
        $this->loopDepth        = 0;
        $this->finallyLoopDepth = -1;
        $this->fold             = 0;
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

    /**
     * The top-level statements in the order Zend compiles them
     * (zend_compile_top_stmt()): the checks of a declare or a namespace,
     * then the statement and what it holds, then the code after a braced
     * namespace (ScriptStructureRules), each in its place among the errors.
     */
    private function visitRoot(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): int
    {
        $budget?->checkpoint($ast->span());
        $structure = new ScriptStructureRules(version: $this->version, bag: $bag);
        // Under a budget each statement returns every feature (visitChildren()).
        $features = 0;

        foreach (CompiledChildren::of($ast) as $index => $statement) {
            $errors = $bag->errorCount();
            $structure->enter(statement: $statement, index: $index);
            $features |= $this->visit(node: $statement, bag: $bag, depth: 1, budget: $budget);
            $structure->leave(statement: $statement, clean: $bag->errorCount() === $errors);
        }

        return $features;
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
            self::KIND_FOLD => $this->visitFold(node: $node, bag: $bag, depth: $depth, budget: $budget),
            self::KIND_BINARY => $this->visitBinary(node: $node, bag: $bag, depth: $depth, budget: $budget),
            default => $this->visitLeaf(node: $node, bag: $bag, depth: $depth, budget: $budget),
        };
    }

    /**
     * `?:` or `??`: where its condition or left side is a constant the
     * parser knows, Zend drops a side when it evaluates the expression as a
     * constant (ConstantFolding). In an initializer the walk leaves that
     * side out; elsewhere it walks it without reporting its class names,
     * which Zend compiles only outside such an evaluation.
     */
    private function visitFold(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($node instanceof TernaryNode || $node instanceof CoalesceNode);
        $kept = ConstantFolding::kept($node);

        if ($kept === null) {
            return $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }

        // Under a budget the side kept returns every feature (visitChildren()).
        $features = 0;
        $previous = $this->fold;

        foreach ($node->children() as $child) {
            $dropped = !\in_array(needle: $child, haystack: $kept, strict: true);

            if (!$dropped || ($previous & self::FOLD_INITIALIZER) === 0) {
                $this->fold = $dropped ? $previous | self::FOLD_DROPPED : $previous;
                $features |= $this->visit(node: $child, bag: $bag, depth: $depth + 1, budget: $budget);
            }
        }

        $this->fold = $previous;

        return $features;
    }

    /**
     * A binary operator. `instanceof` compiles its operand, then resolves
     * its class, unless the operand is a constant (zend_compile_instanceof());
     * a class name holds nothing to check before it.
     */
    private function visitBinary(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($node instanceof BinaryNode);
        $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);

        if ($node->operator() === TokenKind::KwInstanceof && $this->fold === 0 && ConstantTruth::of($node->left()) === null) {
            ClassNameRules::reported(name: $node->right(), bag: $bag, scope: $this->runtimeScope());
        }

        return $features;
    }

    private function runtimeScope(): int
    {
        return $this->inCallable ? $this->classScope : TypeDeclarationRules::SCOPE_CLASS_WITH_PARENT;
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
        $name = $this->messageName($node);
        if ($this->fold === 0) {
            ClassNameRules::check(node: $node, bag: $bag, scope: $this->runtimeScope());
        }
        LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: $name, flags: $this->classFlags, version: $this->version), bag: $bag);

        $features = $node->attributeGroups() !== [] ? self::ATTRIBUTE_CANDIDATE : 0;
        $prevFlags = $this->classFlags;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;
        $prevName = $this->className;
        $prevParentless = $this->parentless;

        $this->classFlags = ($node instanceof InterfaceNode ? LocalDeclarationRules::IN_INTERFACE : 0)
            | ($node instanceof ClassNode && $node->isReadonly() ? LocalDeclarationRules::IN_READONLY_CLASS : 0);
        $this->classScope = TypeDeclarationRules::classScope($node);
        $this->relativeNames = $this->knownRelativeNames($node);
        $this->className = $name;
        $this->parentless = !$node instanceof ClassNode || $node->extends_() === null;

        $features |= $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);

        $this->classFlags = $prevFlags;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;
        $this->className = $prevName;
        $this->parentless = $prevParentless;

        return $features;
    }

    private function visitCallable(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($this->context !== null);
        $inInterface = ($this->classFlags & LocalDeclarationRules::IN_INTERFACE) !== 0;
        FinalPromotionRules::checkOwner(node: $node, inInterface: $inInterface, bag: $bag);
        LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: $this->className, flags: $this->classFlags, version: $this->version), bag: $bag);
        if ($node instanceof ArrowFunctionNode) {
            ControlFlowRules::checkArrowReturn(node: $node, bag: $bag);
        }

        $features = self::callableAttributes($node);
        $prevFlags = $this->classFlags;
        $prevHook = $this->inHook;
        $prevActiveHook = $this->activeHook;
        if (!$node instanceof PropertyHookNode) {
            $this->activeHook = null;
        }
        $prevCallable = $this->inCallable;
        $this->inCallable = true;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;
        $prevReturn = $this->returnKind;
        $prevLoop = $this->loopDepth;
        $prevFinally = $this->finallyLoopDepth;
        $prevFold = $this->fold;
        // A body is compiled as code, whatever expression it is in.
        $this->fold &= ~self::FOLD_INITIALIZER;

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
        $this->activeHook = $prevActiveHook;
        $this->inCallable = $prevCallable;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;
        $this->returnKind = $prevReturn;
        $this->loopDepth = $prevLoop;
        $this->finallyLoopDepth = $prevFinally;
        $this->fold = $prevFold;

        return $features;
    }

    /**
     * The classes PHP 8.5 puts for `self` and `parent` in a type it compiles
     * (zend_compile_single_typename()), as it names them: where it knows the
     * scope, in a class-like but a trait or an anonymous class.
     *
     * @return array{?string, ?string}
     */
    private function knownRelativeNames(ClassNode|InterfaceNode|TraitNode|EnumNode $node): array
    {
        if ($this->version === PhpVersion::Php84 || $node instanceof TraitNode || $node->name() === '') {
            return [null, null];
        }
        $self = $this->typeNames?->declared($node->name()) ?? $node->name();
        $parent = $node instanceof ClassNode ? $node->extends_() : null;
        $parentName = $parent instanceof NameNode
            ? $this->typeNames?->className($parent->name()) ?? \ltrim($parent->name(), '\\')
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
                relativeNames: [...$this->relativeNames, $this->className],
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

        if ($node instanceof PropertyNode || $node instanceof ClassConstantNode) {
            $this->checkValuedMember(node: $node, bag: $bag, budget: $budget);
        } else {
            // A parameter, an enum case, a constant: LocalDeclarationRules checks them with their owner.
            ConstantExpressionRules::checkOwner(node: $node, classScope: $this->classScope, bag: $bag, budget: $budget);
            $this->checkDeclarationType(node: $node, bag: $bag);
        }

        $features = self::memberAttributes($node) | ($node instanceof PropertyNode || ($node instanceof ParamNode && $node->isPromoted())
            ? $this->visitProperty(property: $node, bag: $bag, depth: $depth, budget: $budget)
            : $this->visitParts(node: $node, bag: $bag, depth: $depth, budget: $budget));
        $this->classScope = $prevScope;

        return $features;
    }

    /**
     * The children of a declaration, its initializers as constant
     * expressions. Under a budget the owner's walk returns every feature.
     */
    private function visitParts(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $features     = 0;
        $initializers = ConstantExpressionRules::initializers($node);
        $next         = $depth + 1;

        foreach (CompiledChildren::of($node) as $child) {
            $features |= \in_array(needle: $child, haystack: $initializers, strict: true)
                ? $this->visitInitializer(node: $child, bag: $bag, depth: $next, budget: $budget)
                : $this->visit(node: $child, bag: $bag, depth: $next, budget: $budget);
        }

        return $features;
    }

    /** An initializer of a declaration: Zend evaluates it as a constant before it compiles it. */
    private function visitInitializer(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $previous   = $this->fold;
        $this->fold = $previous | self::FOLD_INITIALIZER;
        $features   = $this->visit(node: $node, bag: $bag, depth: $depth, budget: $budget);
        $this->fold = $previous;

        return $features;
    }

    /**
     * A property's or a class constant's rules in Zend's order
     * (zend_compile_prop_decl(), zend_compile_class_const_decl()), up to
     * the first that reports, where Zend stops: a property's modifiers
     * then its type, a constant's type then its modifiers; then the value
     * (ConstantExpressionRules); then the rules on the declared member
     * (LocalDeclarationRules::checkValue()).
     */
    private function checkValuedMember(PropertyNode|ClassConstantNode $node, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $scope  = new LocalDeclarationScope(class: $this->className, flags: $this->classFlags, version: $this->version);
        $errors = $bag->errorCount();

        if ($node instanceof PropertyNode) {
            LocalDeclarationRules::checkOwner(node: $node, scope: $scope, bag: $bag);
        }

        if ($bag->errorCount() === $errors) {
            $this->checkDeclarationType(node: $node, bag: $bag);
        }

        if ($node instanceof ClassConstantNode && $bag->errorCount() === $errors) {
            LocalDeclarationRules::checkOwner(node: $node, scope: $scope, bag: $bag);
        }

        if ($bag->errorCount() === $errors) {
            ConstantExpressionRules::checkOwner(node: $node, classScope: $this->classScope, bag: $bag, budget: $budget);
        }

        if ($bag->errorCount() === $errors) {
            LocalDeclarationRules::checkValue(node: $node, scope: $scope, bag: $bag);
        }
    }

    /**
     * A property, declared or promoted, in Zend's order: its type and
     * default value, its declaration, its hooks, each checked before and
     * after the walk of its body, the hooked property of a class without a
     * parent, then its attributes. After a first error of these rules the
     * walk goes on, the rules stop: Zend stops there (PropertyDeclarationRules).
     */
    private function visitProperty(PropertyNode|ParamNode $property, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $features = 0;
        $groups   = $property->attributeGroups();
        $next     = $depth + 1;

        // The type and the default: the walk checks no class name of a type, and the default is a constant expression.
        $previous   = $this->fold;
        $this->fold = $previous | self::FOLD_INITIALIZER;

        foreach (CompiledChildren::of($property) as $child) {
            if (!$child instanceof PropertyHookNode && !\in_array(needle: $child, haystack: $groups, strict: true)) {
                $features |= $this->visit(node: $child, bag: $bag, depth: $next, budget: $budget);
            }
        }

        $this->fold = $previous;

        $features |= $this->visitHooks(property: $property, bag: $bag, depth: $next, budget: $budget);

        foreach ($groups as $group) {
            $features |= $this->visit(node: $group, bag: $bag, depth: $next, budget: $budget);
        }

        return $features;
    }

    /**
     * The checks Zend makes of $property as it declares it, then its hooks,
     * each between the checks it makes before and after it compiles the
     * body, then the checks of the hooked property as a whole. $depth is
     * that of the hooks.
     */
    private function visitHooks(PropertyNode|ParamNode $property, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        $features = 0;
        $seen     = [];
        $failed   = self::reported(error: PropertyDeclarationRules::declarationError(property: $property, class: $this->className), bag: $bag)
            || self::reported(error: PropertyDeclarationRules::hooksError(property: $property, flags: $this->classFlags), bag: $bag);

        foreach ($property->hooks() as $hook) {
            $failed = $failed || self::reported(error: PropertyDeclarationRules::hookError(hook: $hook, property: $property, class: $this->className, flags: $this->classFlags), bag: $bag);
            $previous = $this->activeHook;
            $this->activeHook = ['$' . $property->name(), PropertyDeclarationRules::kind($hook)];
            $features |= $this->visit(node: $hook, bag: $bag, depth: $depth, budget: $budget);
            $this->activeHook = $previous;
            $failed = $failed || self::reported(error: PropertyDeclarationRules::compiledHookError(hook: $hook, property: $property, class: $this->className, seen: $seen), bag: $bag);
            $seen[PropertyDeclarationRules::kind($hook)] = $hook;
        }

        if (!$failed && $this->parentless && $property->hooks() !== []) {
            self::reported(error: PropertyDeclarationRules::hookedError(property: $property, class: $this->className, flags: $this->classFlags, version: $this->version), bag: $bag);
        }

        return $features;
    }

    /**
     * Reports $error, a type check's; whether there was one.
     *
     * @param array{string, int, \KaririCode\Parser\ValueObject\Span}|null $error
     */
    private static function reported(?array $error, DiagnosticBag $bag): bool
    {
        if ($error === null) {
            return false;
        }

        $bag->error(code: $error[1], pass: PassKind::TypeCheck, message: $error[0], span: $error[2]);

        return true;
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

    /** A parent hook call resolves the hook before checking for a parent at runtime. */
    private function checkRuntimeName(Node $node, DiagnosticBag $bag): void
    {
        if ($node === $this->hookReceiver) {
            $this->hookReceiver = null;

            return;
        }
        if ($node instanceof StaticCallNode && ($property = self::parentHookProperty($node)) !== null) {
            $receiver = $node->class_();
            \assert($receiver instanceof ClassConstAccessNode);
            $this->hookReceiver = $receiver;
            $method = $node->method();
            $message = $this->hookCallError(property: $property, method: $method);
            if ($message !== null) {
                $bag->error(code: DiagnosticCode::INVALID_PROPERTY_HOOK, pass: PassKind::TypeCheck, message: $message, span: $node->span());
            }

            return;
        }
        ClassNameRules::check(node: $node, bag: $bag, scope: $this->runtimeScope());
    }

    /** Parenthesized property reads and computed variable names are ordinary class expressions. */
    private static function parentHookProperty(StaticCallNode $node): ?string
    {
        $receiver = $node->class_();
        if (!$receiver instanceof ClassConstAccessNode || $receiver->attribute('parenthesized') === true) {
            return null;
        }
        $class = $receiver->class_();
        if (!$class instanceof NameNode || strtolower($class->name()) !== 'parent' || $class->attribute('parenthesized') === true) {
            return null;
        }
        if ($node->nameExpression() !== null || !\in_array(needle: strtolower($node->method()), haystack: ['get', 'set'], strict: true)) {
            return null;
        }

        return self::hookPropertyName($receiver);
    }

    private static function hookPropertyName(ClassConstAccessNode $receiver): ?string
    {
        $variable = $receiver->nameExpression();
        if (!$variable instanceof \KaririCode\Parser\AST\Expr\VariableNode) {
            return null;
        }
        $name = $variable->nameExpression();
        if ($name === null) {
            return $receiver->member();
        }
        if (!$name instanceof LiteralNode) {
            return null;
        }

        return match ($name->literalKind()) {
            TokenKind::LiteralInteger => '$' . intval(str_replace(search: '_', replace: '', subject: $name->value()), 0),
            TokenKind::LiteralString => '$' . substr(string: $name->value(), offset: 1, length: -1),
            default => null,
        };
    }

    private function hookCallError(string $property, string $method): ?string
    {
        $prefix = "Must not use parent::{$property}::{$method}()";

        return match (true) {
            $this->className === '' || $this->classScope === TypeDeclarationRules::SCOPE_NONE => 'Cannot use "parent" when no class scope is active',
            $this->activeHook === null => "{$prefix} outside a property hook",
            $property !== $this->activeHook[0] => "{$prefix} in a different property ({$this->activeHook[0]})",
            strtolower($method) !== $this->activeHook[1] => "{$prefix} in a different property hook ({$this->activeHook[1]})",
            default => null,
        };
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
        if ($this->fold === 0) {
            $this->checkRuntimeName(node: $node, bag: $bag);
        }
        $features = 0;
        if ($node instanceof GotoNode || $node instanceof LabelNode) {
            $features = self::GOTO_CANDIDATE;
        } elseif ($node instanceof PartialApplicationNode) {
            $features = self::PARTIAL_APPLICATION;
        } else {
            $this->checkDeclarationLeaf(node: $node, bag: $bag, depth: $depth, budget: $budget);
        }

        if ($node instanceof AttributeNode) {
            // An attribute's arguments are constant expressions.
            return $features | $this->visitParts(node: $node, bag: $bag, depth: $depth, budget: $budget);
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
        LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: $this->className, flags: $this->classFlags, version: $this->version), bag: $bag);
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
     * A class-like's name in Zend's messages: as declared in its
     * namespace, or for an anonymous class the name
     * zend_generate_anon_class_name() starts with.
     */
    private function messageName(ClassNode|InterfaceNode|TraitNode|EnumNode $node): string
    {
        if (!$node instanceof ClassNode || !$node->isAnonymous()) {
            return $this->typeNames?->declared($node->name()) ?? $node->name();
        }

        $parent    = $node->extends_();
        $interface = $node->implements_()[0] ?? null;

        return Declaration::anonymous(parent: $this->resolvedName($parent), interface: $this->resolvedName($interface));
    }

    /** A class name as Zend resolves it at compile time, or null for no name. */
    private function resolvedName(?Node $name): ?string
    {
        if (!$name instanceof NameNode) {
            return null;
        }

        return $this->typeNames?->className($name->name()) ?? \ltrim($name->name(), '\\');
    }
}
