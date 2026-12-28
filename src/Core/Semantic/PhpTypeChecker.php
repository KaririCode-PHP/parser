<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\AttributeNode;
use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\EnumCaseNode;
use KaririCode\Parser\Core\AST\Decl\EnumNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyHookNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TraitNode;
use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Expr\ArrowFunctionNode;
use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\ClassConstAccessNode;
use KaririCode\Parser\Core\AST\Expr\ClosureNode;
use KaririCode\Parser\Core\AST\Expr\CoalesceNode;
use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\MatchNode;
use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\NamedArgumentNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Expr\PartialApplicationNode;
use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\SpreadNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Core\AST\Expr\TernaryNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Expr\YieldNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\BreakNode;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\AST\Stmt\ContinueNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\DoWhileNode;
use KaririCode\Parser\Core\AST\Stmt\FinallyNode;
use KaririCode\Parser\Core\AST\Stmt\ForEachNode;
use KaririCode\Parser\Core\AST\Stmt\ForStmtNode;
use KaririCode\Parser\Core\AST\Stmt\GotoNode;
use KaririCode\Parser\Core\AST\Stmt\LabelNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Core\AST\Stmt\StaticVariableNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchNode;
use KaririCode\Parser\Core\AST\Stmt\TryCatchNode;
use KaririCode\Parser\Core\AST\Stmt\WhileNode;
use KaririCode\Parser\Contract\VersionAwareTypeChecker;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\Pratt\ConstantTruth;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\WriteTargets;
use KaririCode\Parser\Core\Semantic\Inheritance\CompileTimeLinker;
use KaririCode\Parser\Core\Semantic\Inheritance\Declaration;
use KaririCode\Parser\Core\Semantic\Inheritance\InternalClasses;
use KaririCode\Parser\Core\Semantic\Inheritance\NameScope;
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
 * Finds errors that PHP reports when it compiles a file whose syntax is correct.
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
 * Side effects: reports diagnostics 9701, 9702 and 9810–9831 and the deprecations of
 * class linking (9630) to the bag.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
 *
 * $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
 *
 * $broken = $parser->parse('<?php class A { public readonly int $id { get => 1; } }');
 * $valid  = $parser->parse('<?php class A { public int $id { get => 1; } }');
 *
 * assert($broken->hasErrors() && !$valid->hasErrors());
 * ```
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
     * @var array<class-string, int> O(1) dispatch categories; every concrete AST node in src/Core/AST/ is final,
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
        TryCatchNode::class => self::KIND_FLOW,
        StaticVariableNode::class => self::KIND_LEAF,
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
    /** @var array{string, string}|null The property, with its `$`, and the hook Zend compiles. */
    private ?array $activeHook = null;
    /** The receiver of the parent hook call being checked: Zend compiles no class reference for it. */
    private ?Node $hookReceiver = null;
    /** Whether Zend has a class entry (CG(active_class_entry)): in a class-like, not in a named function in it. */
    private bool $classEntry = false;
    private ?NameScope $typeNames = null;
    /** @var array<int, bool> the top-level functions of the file, by object id: Zend binds them as it compiles them */
    private array $topLevelFunctions = [];
    /** @var array<string, int> the functions bound at compile time so far, lower case, → the line each starts on (CG(function_table)) */
    private array $functionTable = [];
    /** @var array<string, FunctionNode> the same functions, by lower-case name: Zend compiles a call to one with its parameters */
    private array $boundFunctions = [];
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
    private int $returnKind = ControlFlowRules::RETURN_OUTSIDE;

    /** @var array<string, bool> the static variables of the function Zend compiles, a closure's `use` variables among them */
    private array $staticVariables = [];

    /** The declared type of the property whose hooks the walk visits: a get hook returns it. */
    private ?Node $hookType = null;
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
        $this->classEntry       = false;
        $this->typeNames        = null;
        $this->topLevelFunctions = [];
        $this->functionTable    = [];
        $this->boundFunctions   = [];
        $this->className        = '';
        $this->inCallable       = false;
        $this->classScope       = TypeDeclarationRules::SCOPE_NONE;
        $this->relativeNames    = [null, null];
        $this->returnKind       = ControlFlowRules::RETURN_OUTSIDE;
        $this->staticVariables  = [];
        $this->hookType         = null;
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
        $this->topLevelFunctions = self::topLevelFunctions(CompiledChildren::of($ast));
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
        \assert($node instanceof TernaryNode || $node instanceof CoalesceNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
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
        \assert($node instanceof BinaryNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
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
        \assert($node instanceof ClassNode || $node instanceof InterfaceNode || $node instanceof TraitNode || $node instanceof EnumNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
        $this->classLikes[] = $node;
        $name = $this->messageName($node);
        $this->checkNesting(node: $node, bag: $bag);
        if ($this->fold === 0) {
            ClassNameRules::check(node: $node, bag: $bag, scope: $this->runtimeScope());
        }
        if ($node->name() !== '') {
            self::reportImportConflict(node: $node, error: $this->names()->declare(type: 'class', name: $node->name()), bag: $bag);
        }
        LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: $name, flags: $this->classFlags, version: $this->version), bag: $bag);

        $features = $node->attributeGroups() !== [] ? self::ATTRIBUTE_CANDIDATE : 0;
        $prevFlags = $this->classFlags;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;
        $prevName = $this->className;
        $prevParentless = $this->parentless;
        $prevClassEntry = $this->classEntry;

        $this->classFlags = self::classFlagsOf($node);
        $this->classScope = TypeDeclarationRules::classScope($node);
        $this->relativeNames = $this->knownRelativeNames($node);
        $this->className = $name;
        $this->parentless = !$node instanceof ClassNode || $node->extends_() === null;
        $this->classEntry = true;

        $features |= $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);

        $this->classFlags = $prevFlags;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;
        $this->className = $prevName;
        $this->parentless = $prevParentless;
        $this->classEntry = $prevClassEntry;

        return $features;
    }

    /** zend_compile_class_decl(), first: a named class-like in a function of a class. */
    private function checkNesting(ClassNode|InterfaceNode|TraitNode|EnumNode $node, DiagnosticBag $bag): void
    {
        if ($this->classEntry && !($node instanceof ClassNode && $node->isAnonymous())) {
            $bag->error(code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE, pass: PassKind::TypeCheck, message: 'Class declarations may not be nested', span: $node->span());
        }
    }

    /** The names of the namespace section the walk is in. */
    private function names(): NameScope
    {
        return $this->typeNames ??= new NameScope();
    }

    /** zend_compile_use(): an import, unless a class's alias is a reserved word or its name is taken. */
    private function checkImport(UseNode $node, DiagnosticBag $bag): void
    {
        $names = $this->names();
        [$name, $alias] = NameScope::named($node);

        if ($node->type() === 'class' && TypeDeclarationRules::isReservedClassName($alias)) {
            $bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::TypeCheck, message: "Cannot use {$name} as {$alias} because '{$alias}' is a special class name", span: $node->span());
        } else {
            self::reportImportConflict(node: $node, error: $names->importError($node), bag: $bag);
        }
        $names->import($node);
    }

    private static function reportImportConflict(Node $node, ?string $error, DiagnosticBag $bag): void
    {
        if ($error !== null) {
            $bag->error(code: DiagnosticCode::IMPORT_CONFLICT, pass: PassKind::TypeCheck, message: $error, span: $node->span());
        }
    }

    /**
     * zend_begin_func_decl(), before the parameters: an import that took
     * the function's name, `__autoload`, `assert`.
     */
    private function checkFunctionName(FunctionNode $node, DiagnosticBag $bag): void
    {
        $names = $this->names();
        self::reportImportConflict(node: $node, error: $names->declare(type: 'function', name: $node->name()), bag: $bag);
        $message = match (true) {
            strtolower($names->declared($node->name())) === '__autoload' => '__autoload() is no longer supported, use spl_autoload_register() instead',
            strtolower($node->name()) === 'assert' => 'Defining a custom assert() function is not allowed, as the function has special semantics',
            default => null,
        };

        if ($message !== null) {
            $bag->error(code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
    }

    /**
     * zend_compile_func_decl_ex(), last: Zend binds a top-level function
     * once it has compiled it; one the file bound before by that name is an
     * error. A parse has no file name: the message names the line.
     */
    private function bindFunction(FunctionNode $node, DiagnosticBag $bag): void
    {
        $name = $this->names()->declared($node->name());
        $key  = strtolower($name);
        $line = $this->functionTable[$key] ?? null;

        if ($line !== null) {
            $bag->error(code: DiagnosticCode::DUPLICATE_DECLARATION, pass: PassKind::TypeCheck, message: "Cannot redeclare function {$name}() (previously declared on line {$line})", span: $node->span());

            return;
        }

        $this->functionTable[$key] = $node->span()->start->line;
        $this->boundFunctions[$key] = $node;
    }

    /** The checks of $node in code Zend compiles to run, not to fold. */
    private function checkRuntime(Node $node, DiagnosticBag $bag): void
    {
        $this->checkRuntimeName(node: $node, bag: $bag);
        FoldedOperandRules::check(node: $node, bag: $bag);

        if ($node instanceof FunctionCallNode) {
            $this->checkKnownCall(node: $node, bag: $bag);
        }
    }

    /**
     * zend_compile_args() for a call to a function the file bound before
     * it: Zend reads an argument its parameter takes by value, so an append
     * in it is an error. Any other call Zend leaves to run time.
     */
    private function checkKnownCall(FunctionCallNode $node, DiagnosticBag $bag): void
    {
        $callee   = $node->callee();
        $name     = $callee instanceof NameNode ? $this->typeNames?->functionName($callee->name()) : null;
        $function = $name === null ? null : $this->boundFunctions[strtolower($name)] ?? null;
        $append   = $function === null ? null : self::readAppend(params: $function->params(), arguments: $node->arguments());

        if ($append !== null) {
            $bag->error(code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, pass: PassKind::TypeCheck, message: 'Cannot use [] for reading', span: $append->span());
        }
    }

    /**
     * The first argument a parameter of $params takes by value that reads
     * an append. Zend stops at an unpacking and at a positional argument
     * after a named one: the error of either comes first, and after an
     * unpacking it leaves the named ones to run time.
     *
     * @param list<ParamNode> $params
     * @param list<Node>      $arguments
     */
    private static function readAppend(array $params, array $arguments): ?Node
    {
        $named = false;

        foreach ($arguments as $position => $argument) {
            if ($argument instanceof NamedArgumentNode) {
                $named   = true;
                $value   = $argument->value();
                $byValue = self::takesByName(params: $params, name: $argument->name());
            } elseif ($named || $argument instanceof SpreadNode) {
                return null;
            } else {
                $value   = $argument;
                $byValue = self::takesByPosition(params: $params, position: $position);
            }

            if ($byValue && self::readsAppend($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Whether the parameter named $name takes its argument by value
     * (zend_get_arg_num()): one no parameter has, or a variadic one has,
     * Zend leaves to run time.
     *
     * @param list<ParamNode> $params
     */
    private static function takesByName(array $params, string $name): bool
    {
        foreach ($params as $param) {
            if ($param->name() === $name && !$param->isVariadic()) {
                return !$param->isByRef();
            }
        }

        return false;
    }

    /**
     * Whether the parameter at $position takes its argument by value
     * (zend_check_arg_send_type()): past the parameters, a variadic last
     * one takes it, and none takes it by value.
     *
     * @param list<ParamNode> $params
     */
    private static function takesByPosition(array $params, int $position): bool
    {
        $param = $params[$position] ?? null;

        if ($param === null && $params !== []) {
            $last  = $params[\array_key_last($params)];
            $param = $last->isVariadic() ? $last : null;
        }

        return $param === null || !$param->isByRef();
    }

    /**
     * Whether reading $node reads an append: one in its chain of dimensions
     * and properties. It leaves those the parser reports: an append to
     * `$GLOBALS`, and any in a nullsafe chain, which Zend reads wherever.
     */
    private static function readsAppend(Node $node): bool
    {
        if (WriteTargets::isShortCircuited($node) || WriteTargets::hasGlobalsAppend($node)) {
            return false;
        }

        while ($node instanceof ArrayAccessNode || $node instanceof PropertyAccessNode) {
            if ($node instanceof ArrayAccessNode && $node->index() === null) {
                return true;
            }
            $node = $node instanceof ArrayAccessNode ? $node->array() : $node->object();
        }

        return false;
    }

    /**
     * The functions Zend compiles as top-level statements
     * (zend_compile_top_stmt()): in the file, a namespace or a block of
     * them, not in any other statement.
     *
     * @param list<Node> $statements
     *
     * @return array<int, bool>
     */
    private static function topLevelFunctions(array $statements): array
    {
        $functions = [];

        while ($statements !== []) {
            $statement = \array_pop($statements);

            if ($statement instanceof FunctionNode) {
                $functions[spl_object_id($statement)] = true;
            } elseif ($statement instanceof NamespaceNode || $statement instanceof BlockNode) {
                \array_push($statements, ...$statement->children());
            }
        }

        return $functions;
    }

    private static function classFlagsOf(ClassNode|InterfaceNode|TraitNode|EnumNode $node): int
    {
        return ($node instanceof InterfaceNode ? LocalDeclarationRules::IN_INTERFACE : 0)
            | ($node instanceof ClassNode && $node->isReadonly() ? LocalDeclarationRules::IN_READONLY_CLASS : 0)
            | ($node instanceof EnumNode ? LocalDeclarationRules::IN_ENUM : 0);
    }

    private function visitCallable(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($this->context !== null); // visitClassLike() or visitRoot() sets the context before any callable or member is visited, and neither analyser follows state across calls (E-077).
        if ($node instanceof FunctionNode) {
            $this->checkFunctionName(node: $node, bag: $bag);
        }
        $inInterface = ($this->classFlags & LocalDeclarationRules::IN_INTERFACE) !== 0;
        FinalPromotionRules::checkOwner(node: $node, inInterface: $inInterface, bag: $bag);
        LocalDeclarationRules::checkOwner(node: $node, scope: new LocalDeclarationScope(class: $this->className, flags: $this->classFlags, version: $this->version), bag: $bag);

        $prevFlags = $this->classFlags;
        $prevHook = $this->inHook;
        $prevActiveHook = $this->activeHook;
        if (!$node instanceof PropertyHookNode) {
            $this->activeHook = null;
        }
        $prevCallable = $this->inCallable;
        $this->inCallable = true;
        $prevClassEntry = $this->classEntry;
        $prevScope = $this->classScope;
        $prevRelative = $this->relativeNames;
        $prevReturn = $this->returnKind;
        $prevStatics = $this->staticVariables;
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
        $this->returnKind = ControlFlowRules::returnKind(node: $node, inherited: $prevReturn, inClass: $this->classEntry, hookType: $this->hookType);
        $this->staticVariables = self::useVariables($node);
        $this->loopDepth = 0;
        $this->finallyLoopDepth = -1;

        $features = $this->visitCallableParts(node: $node, bag: $bag, depth: $depth, budget: $budget);
        if ($this->topLevelFunctions[spl_object_id($node)] ?? false) {
            \assert($node instanceof FunctionNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
            $this->bindFunction(node: $node, bag: $bag);
        }

        $this->classFlags = $prevFlags;
        $this->inHook = $prevHook;
        $this->activeHook = $prevActiveHook;
        $this->inCallable = $prevCallable;
        $this->classEntry = $prevClassEntry;
        $this->classScope = $prevScope;
        $this->relativeNames = $prevRelative;
        $this->returnKind = $prevReturn;
        $this->staticVariables = $prevStatics;
        $this->loopDepth = $prevLoop;
        $this->finallyLoopDepth = $prevFinally;
        $this->fold = $prevFold;

        return $features;
    }

    /**
     * The parts of a callable in the order Zend compiles them
     * (zend_compile_func_decl_ex()): its attributes and parameters, then,
     * for a generator, the check of its declared type
     * (zend_mark_function_as_generator()), then its body; an arrow
     * function returns its body. The parts are at $depth, that of the
     * callable: its body nests the statements in it.
     */
    private function visitCallableParts(Node $node, DiagnosticBag $bag, int $depth, ?ResourceBudget $budget): int
    {
        \assert($node instanceof FunctionNode || $node instanceof MethodNode || $node instanceof ClosureNode || $node instanceof ArrowFunctionNode || $node instanceof PropertyHookNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
        $features = self::callableAttributes($node);
        $body     = ControlFlowRules::isGenerator($node) ? $node->body() : null;

        foreach (CompiledChildren::of($node) as $child) {
            if ($child === $body) {
                $this->checkGeneratorType(node: $node, bag: $bag);
            }
            $features |= $this->visit(node: $child, bag: $bag, depth: $depth, budget: $budget);
        }
        if ($node instanceof ArrowFunctionNode) {
            ControlFlowRules::checkArrowReturn(node: $node, returnKind: $this->returnKind, bag: $bag);
        }

        return $features;
    }

    private function checkGeneratorType(FunctionNode|MethodNode|ClosureNode|ArrowFunctionNode|PropertyHookNode $node, DiagnosticBag $bag): void
    {
        \assert($this->context !== null); // visitClassLike() or visitRoot() sets the context before any callable or member is visited, and neither analyser follows state across calls (E-077).
        $message = TypeDeclarationRules::generatorError(
            type: $node instanceof PropertyHookNode ? $this->hookType : $node->returnType(),
            void: $node instanceof PropertyHookNode && $node->hookKind() === PropertyHookKind::Set,
            scope: new TypeDeclarationScope(classScope: $this->classScope, context: $this->context, names: $this->typeNames, relativeNames: [...$this->relativeNames, $this->className]),
        );

        if ($message !== null) {
            $bag->error(code: DiagnosticCode::INVALID_NEVER_RETURN, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
    }

    /**
     * The static variables a callable starts with: a closure's `use`
     * variables, which Zend binds as static ones (zend_compile_closure_uses()).
     *
     * @return array<string, bool>
     */
    private static function useVariables(Node $node): array
    {
        $names = [];

        foreach ($node instanceof ClosureNode ? $node->uses() : [] as $use) {
            $variable = $use instanceof UnaryNode ? $use->operand() : $use;

            if ($variable instanceof VariableNode) {
                $names[$variable->name()] = true;
            }
        }

        return $names;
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
            // Zend leaks no class scope into a named function, even one declared in a method.
            $this->classScope = TypeDeclarationRules::SCOPE_NONE;
            $this->relativeNames = [null, null];
            $this->classEntry = false;
        }
    }

    private function checkDeclarationType(Node $node, DiagnosticBag $bag): void
    {
        \assert($this->context !== null); // visitClassLike() or visitRoot() sets the context before any callable or member is visited, and neither analyser follows state across calls (E-077).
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
        \assert($this->context !== null); // visitClassLike() or visitRoot() sets the context before any callable or member is visited, and neither analyser follows state across calls (E-077).
        $prevScope = $this->classScope;

        if ($node instanceof EnumCaseNode && ($this->classFlags & LocalDeclarationRules::IN_ENUM) === 0) {
            // zend_compile_enum_case(), first.
            $bag->error(code: DiagnosticCode::INVALID_ENUM_MEMBER, pass: PassKind::TypeCheck, message: 'Case can only be used in enums', span: $node->span());
        }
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
        if ($node instanceof ConstNode) {
            $this->declareConstants(node: $node, bag: $bag);
        }

        return $features;
    }

    /**
     * zend_compile_const_decl(), once it has compiled each value: a
     * constant named `true`, `false` or `null`, then one whose name an
     * import took.
     */
    private function declareConstants(ConstNode $node, DiagnosticBag $bag): void
    {
        foreach (array_keys($node->constants()) as $name) {
            if (\in_array(needle: strtolower($name), haystack: ['true', 'false', 'null'], strict: true)) {
                $bag->error(code: DiagnosticCode::DUPLICATE_DECLARATION, pass: PassKind::TypeCheck, message: "Cannot redeclare constant '{$name}'", span: $node->span());

                continue;
            }
            self::reportImportConflict(node: $node, error: $this->names()->declareConstant($name), bag: $bag);
        }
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

        $prevHookType   = $this->hookType;
        $this->hookType = $property->type();

        foreach ($property->hooks() as $hook) {
            $failed = $failed || self::reported(error: PropertyDeclarationRules::hookError(hook: $hook, property: $property, class: $this->className, flags: $this->classFlags), bag: $bag);
            $previous = $this->activeHook;
            $this->activeHook = ['$' . $property->name(), PropertyDeclarationRules::kind($hook)];
            $features |= $this->visit(node: $hook, bag: $bag, depth: $depth, budget: $budget);
            $this->activeHook = $previous;
            $failed = $failed || self::reported(error: PropertyDeclarationRules::compiledHookError(hook: $hook, property: $property, class: $this->className, seen: $seen), bag: $bag);
            $seen[PropertyDeclarationRules::kind($hook)] = $hook;
        }

        $this->hookType = $prevHookType;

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
        \assert($node instanceof PropertyNode || $node instanceof ParamNode || $node instanceof ClassConstantNode || $node instanceof EnumCaseNode || $node instanceof ConstNode); // the dispatch table sends only these classes here, and no analyser follows a class-keyed map (E-077).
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
        if ($node instanceof ReturnNode) {
            $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
            ControlFlowRules::checkReturn(node: $node, returnKind: $this->returnKind, bag: $bag);

            return $features;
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

    /**
     * The class names a runtime reference makes Zend resolve, with the class
     * scope `self`, `parent` and `static` need (ClassNameRules); a parent
     * hook call, Zend checks as such (ParentHookCall), and not its receiver.
     */
    private function checkRuntimeName(Node $node, DiagnosticBag $bag): void
    {
        if ($node === $this->hookReceiver) {
            $this->hookReceiver = null;

            return;
        }
        $hook = $node instanceof StaticCallNode || $node instanceof PartialApplicationNode ? ParentHookCall::of($node) : null;
        if ($hook === null) {
            ClassNameRules::check(node: $node, bag: $bag, scope: $this->runtimeScope());

            return;
        }
        $this->hookReceiver = $hook->receiver;
        $message = $hook->error(classEntry: $this->classEntry, activeHook: $this->activeHook);
        if ($message !== null) {
            $bag->error(code: DiagnosticCode::INVALID_PROPERTY_HOOK, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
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
            $this->checkImport(node: $node, bag: $bag);

            return $budget !== null ? self::ALL_FEATURES : 0;
        }
        $this->checkStatement(node: $node, bag: $bag);
        if ($this->fold === 0) {
            $this->checkRuntime(node: $node, bag: $bag);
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

    /**
     * The checks of a statement before Zend compiles its parts: a static
     * variable's, a trait use's in an interface (zend_compile_use_trait(),
     * before it resolves the first trait's name).
     */
    private function checkStatement(Node $node, DiagnosticBag $bag): void
    {
        if ($node instanceof StaticVariableNode) {
            $this->checkStaticVariable(node: $node, bag: $bag);
        } elseif ($node instanceof TraitUseNode && ($this->classFlags & LocalDeclarationRules::IN_INTERFACE) !== 0) {
            $bag->error(code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE, pass: PassKind::TypeCheck, message: LocalDeclarationRules::interfaceTraitError(use: $node, interface: $this->className), span: $node->span());
        }
    }

    /** zend_compile_static_var(): a variable the function has made static already, a closure's `use` one included. */
    private function checkStaticVariable(StaticVariableNode $node, DiagnosticBag $bag): void
    {
        $name = $node->variable()->name();

        if ($this->staticVariables[$name] ?? false) {
            $bag->error(code: DiagnosticCode::DUPLICATE_DECLARATION, pass: PassKind::TypeCheck, message: "Duplicate declaration of static variable {$name}", span: $node->span());
        }

        $this->staticVariables[$name] = true;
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
        // zend_compile_namespace(), after the checks of its place (ScriptStructureRules).
        if (strtolower($node->name() ?? '') === 'namespace') {
            $bag->error(code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE, pass: PassKind::TypeCheck, message: "Cannot use '{$node->name()}' as namespace name", span: $node->span());
        }
        if ($node->attribute('bracedNamespace') === true || $node->statements() !== []) {
            $prevNames = $this->typeNames;
            $this->typeNames = new NameScope($node->name() ?? '');
            $features = $this->visitChildren(node: $node, bag: $bag, depth: $depth, budget: $budget);
            $this->typeNames = $prevNames;

            return $features;
        }
        $this->typeNames = new NameScope($node->name() ?? '');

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
