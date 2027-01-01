<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Contract\Binder;
use KaririCode\Parser\Contract\BudgetAwareBinder;
use KaririCode\Parser\Contract\BudgetAwareTypeChecker;
use KaririCode\Parser\Contract\Parser;
use KaririCode\Parser\Contract\TypeChecker;
use KaririCode\Parser\Contract\VersionAwareTypeChecker;
use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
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
use KaririCode\Parser\Core\AST\Decl\TraitAliasNode;
use KaririCode\Parser\Core\AST\Decl\TraitNode;
use KaririCode\Parser\Core\AST\Decl\TraitPrecedenceNode;
use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr\AssignNode;
use KaririCode\Parser\Core\AST\Expr\CastNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\BreakNode;
use KaririCode\Parser\Core\AST\Stmt\CatchNode;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\AST\Stmt\ContinueNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\DoWhileNode;
use KaririCode\Parser\Core\AST\Stmt\EchoNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\FinallyNode;
use KaririCode\Parser\Core\AST\Stmt\ForEachNode;
use KaririCode\Parser\Core\AST\Stmt\ForStmtNode;
use KaririCode\Parser\Core\AST\Stmt\GlobalNode;
use KaririCode\Parser\Core\AST\Stmt\GotoNode;
use KaririCode\Parser\Core\AST\Stmt\HaltCompilerNode;
use KaririCode\Parser\Core\AST\Stmt\IfNode;
use KaririCode\Parser\Core\AST\Stmt\InlineHtmlNode;
use KaririCode\Parser\Core\AST\Stmt\LabelNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Core\AST\Stmt\StaticVariableNode;
use KaririCode\Parser\Core\AST\Stmt\StaticVarNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchCaseNode;
use KaririCode\Parser\Core\AST\Stmt\SwitchNode;
use KaririCode\Parser\Core\AST\Stmt\ThrowNode;
use KaririCode\Parser\Core\AST\Stmt\TryCatchNode;
use KaririCode\Parser\Core\AST\Stmt\UnsetNode;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Core\AST\Stmt\WhileNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Lexer\CommentBuffer;
use KaririCode\Parser\Core\Lexer\NativeTokenStream;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Core\Parser\Pratt\TokenClass;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Core\Semantic\ConstantExpressionRules;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Diagnostic;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\SemanticContext;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Turns PHP source, finished or broken, into a tree and the list of what is wrong
 * with it. It lexes and parses, then binds and type-checks when a Binder and a
 * TypeChecker are injected, and returns the tree with every diagnostic; syntax errors become ErrorNodes and diagnostics, never
 * exceptions.
 *
 * Preconditions: `$source` is PHP source, text before the open tag included;
 * `bind` and `typeCheck` take effect only with a binder (and a type checker)
 * injected.
 *
 * Thread-safety: parse() resets the per-parse state (diagnostics, recovery
 * budget) on entry; one instance parses one source at a time and may be
 * reused for the next.
 *
 * Side effects: with `optimize`, stores syntactically clean trees in its
 * AstCache; no I/O.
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
 * $result = $parser->parse('<?php function total(int $cents): int { return $cents; }');
 * assert(!$result->hasErrors() && $result->ast !== null);
 *
 * $broken = $parser->parse('<?php $total = ;');
 * assert($broken->hasErrors() && $broken->ast !== null);
 * ```
 *
 * References: ADR-001 (Pratt expressions), ADR-002 (recovery), ADR-009
 * (optimize pass); SPEC-003. ARFA 1.3 P5: diagnostics and timings per pass.
 *
 * @phpstan-type Modifiers array{visibility: ?Visibility, write: ?Visibility, static: bool, abstract: bool, final: bool, readonly: bool}
 *
 * @api
 */
final class PhpParser implements Parser, StatementContext
{
    private readonly PhpLexer $lexer;

    private readonly ExpressionParser $expr;

    /** The write context of $expr (ADR-016), which statements consult too. */
    private readonly WriteContext $writes;

    /** The deprecations of $expr (ADR-016), which statements note too. */
    private readonly Deprecations $deprecations;

    private readonly NativeTokenStream $native;

    private DiagnosticBag $bag;

    private ErrorRecovery $recovery;

    /** Comments the lexer of the current parse has passed (ADR-015). */
    private CommentBuffer $comments;

    /** Statements entered and not yet left (ErrorRecovery::MAX_DEPTH). */
    private int $depth = 0;

    /**
     * Whether a closing tag stood for an empty statement of the file's
     * top-level list, as Zend's parser reads it (`;`), since the last
     * statement: the list it is in marks the next one `afterEmptyStatement`
     * (ScriptStructureRules, zend_is_first_statement()).
     */
    private bool $emptyStatement = false;

    /** Whether parseHaltCompiler() read the `__halt_compiler` that ended the scan. */
    private bool $halted = false;

    /**
     * The depth of the statements Zend's grammar calls top statements: those
     * of the file, or of a braced namespace's body, where `const`, `use`,
     * namespaces and `__halt_compiler()` may stand.
     */
    private int $topDepth = 1;

    /** The namespace the statements being parsed belong to; empty for the global one. */
    private string $namespace = '';

    private bool $parsing = false;

    private const int MAX_INDEXED_SOURCE_BYTES = 65536;

    /** @var Modifiers */
    private const array NO_MODIFIERS = ['visibility' => null, 'write' => null, 'static' => false, 'abstract' => false, 'final' => false, 'readonly' => false];

    /** The member modifiers, by token kind, with their bits (ModifierRules::CODES), here for OPcache to fold. */
    private const array MODIFIERS = [
        'KwPublic' => 1, 'KwProtected' => 2, 'KwPrivate' => 4, 'KwPublicSet' => 8, 'KwProtectedSet' => 16,
        'KwPrivateSet' => 32, 'KwStatic' => 64, 'KwAbstract' => 128, 'KwFinal' => 256, 'KwReadonly' => 512,
        'KwVar' => 1024,
    ];

    /** A member list's target code (ModifierRules::TARGETS), by the token after the list; a property's is 0. */
    private const array MODIFIER_TARGETS = ['KwFunction' => 2048, 'KwConst' => 4096];

    /** The class modifiers, by token kind, with their bits in parseClassModifiers()'s mask. */
    private const array CLASS_MODIFIERS = ['KwAbstract' => 1, 'KwFinal' => 2, 'KwReadonly' => 4];

    /** The member modifiers a trait alias may be written with, other than a visibility and final (aliasModifier()). */
    private const array ALIAS_MODIFIERS = [
        'KwStatic' => true, 'KwAbstract' => true, 'KwReadonly' => true,
        'KwPublicSet' => true, 'KwProtectedSet' => true, 'KwPrivateSet' => true,
    ];

    /** A parameter list's target code (ModifierRules::TARGETS). */
    private const int PARAMETER_TARGET = 6144;

    /** The shift of a modifier list's length in its key (ModifierRules::LENGTH_SHIFT). */
    private const int MODIFIER_LENGTH_SHIFT = 13;

    /** The member modifiers Zend's grammar takes before a hook, as its messages spell them (zend_modifier_token_to_string()), by token kind. */
    private const array HOOK_MODIFIERS = [
        'KwPublic' => 'public', 'KwProtected' => 'protected', 'KwPrivate' => 'private', 'KwPublicSet' => 'public(set)',
        'KwProtectedSet' => 'protected(set)', 'KwPrivateSet' => 'private(set)', 'KwStatic' => 'static',
        'KwAbstract' => 'abstract', 'KwFinal' => 'final', 'KwReadonly' => 'readonly',
    ];
    private const int MAX_INDEXED_TOKENS = 16384;

    /** Mirrors ErrorRecovery::MAX_DEPTH so OPcache folds it into a literal int without FETCH_CLASS_CONSTANT. */
    private const int MAX_DEPTH = 1024;

    /** What PHP's messages call each class-like declaration, by keyword. */
    private const array CLASS_KINDS = ['KwClass' => 'class', 'KwInterface' => 'interface', 'KwTrait' => 'trait', 'KwEnum' => 'enum'];

    /** The reserved class names Zend lexes as T_STRING (zend_is_reserved_class_name()); `static`, `array` and `callable` are its tokens. */
    private const array RESERVED_CLASS_NAMES = [
        'KwBool' => true, 'KwInt' => true, 'KwFloat' => true, 'KwString' => true, 'KwVoid' => true, 'KwNever' => true, 'KwNull' => true,
        'KwTrue' => true, 'KwFalse' => true, 'KwMixed' => true, 'KwIterable' => true, 'KwObject' => true, 'KwSelf' => true, 'KwParent' => true,
    ];

    /** Kinds that start a parameter with no type: its variable, `&` or `...`. */
    private const array UNTYPED_PARAMETER = ['Variable' => true, 'Ampersand' => true, 'Ellipsis' => true];

    /** @var list<TokenKind> Immutable terminator lists for parseStatementsUntil() (avoids per-block array allocation). */
    private const array BLOCK_END = [TokenKind::RightBrace];

    /** @var list<TokenKind> */
    private const array IF_ALT_END = [TokenKind::KwElseif, TokenKind::KwElse, TokenKind::KwEndIf];

    /** @var list<TokenKind> */
    private const array ENDIF_END = [TokenKind::KwEndIf];

    /** The kinds that start a statement of Zend's grammar and no operand, by name. */
    private const array STATEMENT_START = [
        'CastVoid' => true, 'LeftBrace' => true, 'KwIf' => true, 'KwWhile' => true, 'KwDo' => true, 'KwFor' => true, 'KwForeach' => true,
        'KwSwitch' => true, 'KwBreak' => true, 'KwContinue' => true, 'KwReturn' => true, 'KwEcho' => true, 'KwTry' => true,
        'KwGoto' => true, 'KwDeclare' => true, 'KwUnset' => true, 'KwGlobal' => true,
    ];

    /** @var list<TokenKind> What makes `readonly` a modifier of a class: otherwise it is a function name. */
    private const array READONLY_CLASS = [TokenKind::KwClass, TokenKind::KwFinal, TokenKind::KwAbstract, TokenKind::KwReadonly];

    private float $lexMs = 0.0;

    /**
     * The member lists Zend takes, by key (ModifierRules::sets()).
     *
     * @var array<int, Modifiers>
     */
    private readonly array $modifierSets;

    /**
     * The tokens a streamed cursor read last, by position (streamedKind()).
     *
     * @var array<int, Token>
     */
    private array $streamed = [];

    /**
     * Whether the last syntax pass may hold a node Php85CompatibilityRules
     * reports: true unless a fresh, unbudgeted parse built none.
     */
    private bool $php86Syntax = true;

    public function __construct(
        private readonly ?Binder      $binder = null,
        private readonly ?TypeChecker $typeChecker = null,
        private readonly AstCache     $cache = new AstCache(),
    ) {
        $this->lexer    = new PhpLexer();
        $this->native   = new NativeTokenStream();
        $this->expr     = new ExpressionParser($this);
        $this->writes   = $this->expr->writes;
        $this->deprecations = $this->expr->deprecations;
        $this->bag      = new DiagnosticBag();
        $this->recovery = new ErrorRecovery();
        $this->comments = new CommentBuffer();
        $this->modifierSets = ModifierRules::sets();
    }

    #[\Override]
    public function parse(string $source, ?ParseConfig $config = null): ParseResult
    {
        if ($this->parsing) {
            throw new \LogicException('PhpParser does not support reentrant parsing');
        }

        $this->parsing = true;

        try {
            return $this->parseOnce($source, $config);
        } finally {
            $this->parsing = false;
        }
    }

    private function parseOnce(string $source, ?ParseConfig $config): ParseResult
    {
        $config         = $config ?? new ParseConfig();
        $this->bag      = new DiagnosticBag();
        $this->recovery = new ErrorRecovery($config->errorBudget);
        $budget = $config->limits === null ? null : new ResourceBudget($config->limits, $this->bag);

        try {
            $budget?->acceptSource($source);
            [$ast, $timings] = $this->parseSyntax($source, $config->optimize && $budget === null, $budget);
            $budget?->observe($ast);

            if ($config->targetVersion === PhpVersion::Php84) {
                $this->bag->clearCascade();
                Php84CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);
            }

            if ($config->targetVersion === PhpVersion::Php86) {
                $this->reportPhp86Rejects($ast);
            } else {
                $this->bag->clearCascade();

                Php85CompatibilityRules::checkWrites($ast, $this->bag);

                // A parse that built none of the nodes the rules report has
                // nothing to report; skip walking the whole tree. Budgeted
                // parses keep the walk for its checkpoints.
                if ($budget !== null || $this->php86Syntax) {
                    Php85CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget, defaults: !$this->checksHooks($config));
                }
            }

            if ($ast->attribute('deprecations') !== null) {
                $this->reportNotes($ast, $config);
            }
            $timings = $this->runSemantic($ast, $config, $timings, $budget);
            $budget?->checkpoint($ast->span());

            return new ParseResult(ast: $ast, diagnostics: $this->bag, passTimings: $timings);
        } catch (ResourceExhausted) {
            return new ParseResult(null, $this->bag);
        }
    }

    /** @return array{Node, array<string, float>} */
    private function parseSyntax(string $source, bool $optimize, ?ResourceBudget $budget): array
    {
        $timings = [];
        $t0 = \hrtime(true);
        $ast = $optimize ? $this->cache->get($source) : null;
        $optimizeMs = self::elapsedMs($t0);
        // A cached tree was built by an earlier parse: assume it may hold any node.
        $this->php86Syntax = true;

        if ($ast === null) {
            // Statement parsing notes its reported nodes in the expression
            // parser too: one flag for the whole syntax pass.
            $this->expr->takePhp86Syntax();
            $this->namespace = '';
            $this->depth     = 0;
            $this->topDepth  = 1;
            $this->emptyStatement = false;
            $this->halted         = false;
            $this->lexMs = 0.0;
            $cursor = $budget === null && \strlen($source) <= self::MAX_INDEXED_SOURCE_BYTES
                ? $this->tryIndexedCursor($source) : null;
            if ($cursor === null) {
                // A probe that declined may have recorded comments: lex anew.
                $this->comments = new CommentBuffer();

                // Retain the original generator in this frame through resource
                // exhaustion and unwind, rather than transferring ownership
                // of a nested generator chain from a helper.
                $tokens = $this->timedTokens($this->lexer->tokens(source: $source, bag: $this->bag, budget: $budget, comments: $this->comments));
                $cursor = new TokenCursor(generator: $budget === null ? $tokens : $budget->tokens($tokens), bag: $this->bag, budget: $budget, retainHistory: false);
            }
            $lexBeforeParse = $this->lexMs;

            $t0 = \hrtime(true);

            try {
                $ast = $this->parseProgram($cursor);
            } finally {
                // Taken whether or not the parse completes: the next one starts clean.
                $notes = [$this->writes->takeWrites(), $this->deprecations->take(), $this->writes->takeRejects()];
            }

            $this->reportMisplacedHalt($cursor);
            $ast = self::withNotes($ast, $notes, $source);

            $this->php86Syntax = $this->expr->takePhp86Syntax();
            $timings[PassKind::Lex->name] = $this->lexMs;
            $timings[PassKind::Parse->name] = \max(0.0, self::elapsedMs($t0) - ($this->lexMs - $lexBeforeParse));

            if ($optimize && $this->bag->isEmpty()) {
                $t0 = \hrtime(true);
                $this->cache->put($source, $ast);
                $optimizeMs += self::elapsedMs($t0);
            }
        }

        if ($optimize) {
            $timings[PassKind::Optimize->name] = $optimizeMs;
        }

        return [$ast, $timings];
    }

    /**
     * What the parse noted on $ast (Deprecations): the deprecations of the
     * target version, and the hook errors when no PhpTypeChecker reports
     * them in Zend's order.
     */
    private function reportNotes(Node $ast, ParseConfig $config): void
    {
        Deprecations::report(tree: $ast, target: $config->targetVersion, bag: $this->bag);

        if (!$this->checksHooks($config)) {
            Deprecations::reportHookErrors(tree: $ast, bag: $this->bag);
        }
    }

    /**
     * Whether PhpTypeChecker runs after the parse: it checks the hooks in
     * Zend's order (PropertyDeclarationRules), and the default value of a
     * readonly property with Zend's error (LocalDeclarationRules).
     */
    private function checksHooks(ParseConfig $config): bool
    {
        return $config->bind && $this->binder !== null && $config->typeCheck && $this->typeChecker instanceof PhpTypeChecker;
    }

    /**
     * Notes the hook names other than get and set of a property, declared
     * or promoted, and its hook list when $empty, with Zend's messages and
     * the class the parse is in (`class@anonymous` for an anonymous one).
     */
    private function noteHooks(PropertyNode|ParamNode $property, bool $empty): void
    {
        $where = $this->deprecations->className() . '::$' . $property->name();

        if ($empty) {
            $this->deprecations->noteHookError('Property hook list must not be empty', $property->span());
        }

        foreach ($property->hooks() as $hook) {
            /** @var ?string $name the name as written, when not exactly get or set; Node's attribute bag holds mixed (E-077). */
            $name = $hook->attribute('name');

            if ($name !== null && !\in_array(needle: \strtolower($name), haystack: ['get', 'set'], strict: true)) {
                $this->deprecations->noteHookError("Unknown hook \"{$name}\" for property {$where}, expected \"get\" or \"set\"", $hook->span());
            }
        }
    }

    /** The errors only PHP 8.6 reports, which its parse noted on $ast (WriteContext). */
    private function reportPhp86Rejects(Node $ast): void
    {
        /** @var list<array{string, Span}> $rejects Node's attribute bag holds mixed; this parser writes 'php86Rejects' as this list (E-077). */
        $rejects = $ast->attribute('php86Rejects') ?? [];

        if ($rejects !== []) {
            $this->bag->clearCascade();
        }

        foreach ($rejects as [$message, $span]) {
            $this->bag->error(code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, pass: PassKind::Parse, message: $message, span: $span);
        }
    }

    /**
     * $ast holding the notes of its parse: the writes only PHP 8.6 accepts
     * and the errors only it reports (WriteContext), and the deprecations,
     * each with the version that deprecates it (Deprecations and, for a
     * source that names $http_response_header, ResponseHeaderReads). A
     * cached tree keeps them too.
     *
     * @param array{list<array{string, Span}>, list<array{?PhpVersion, string, Span}>, list<array{string, Span}>} $notes
     */
    private static function withNotes(Node $ast, array $notes, string $source): Node
    {
        [$writes, $deprecations, $rejects] = $notes;
        // The reads of $http_response_header PHP 8.5 deprecates need the
        // order Zend compiles a body in: a walk of the tree, for the
        // sources that name the variable (ADR-016 amendment).
        $deprecations                      = \str_contains($source, 'http_response_header') ? [...$deprecations, ...ResponseHeaderReads::of($ast)] : $deprecations;
        $ast                               = $writes === [] ? $ast : $ast->withAttribute('php86Writes', $writes);
        $ast                               = $rejects === [] ? $ast : $ast->withAttribute('php86Rejects', $rejects);

        return $deprecations === [] ? $ast : $ast->withAttribute('deprecations', $deprecations);
    }

    /**
     * The indexed fast path is bounded and transactional. If lexical analysis
     * emits any diagnostic, discard the probe and replay the original stream:
     * lexer/parser cascade ordering must remain unchanged.
     */
    private function tryIndexedCursor(string $source): ?TokenCursor
    {
        $start   = \hrtime(true);
        $columns = $this->native->columns($source, $this->comments = new CommentBuffer());

        if ($columns !== null) {
            $this->lexMs = self::elapsedMs($start);

            return \count($columns[0]) <= self::MAX_INDEXED_TOKENS ? TokenCursor::fromColumns($columns, $this->bag) : null;
        }

        $tokens = $this->lexIndexed($source);
        $this->lexMs = self::elapsedMs($start);

        return $tokens === null ? null : TokenCursor::fromTokens(tokens: $tokens, bag: $this->bag, retainHistory: false);
    }

    /**
     * PhpLexer's stream as a list when it fits the indexed bounds and
     * reports no diagnostic; the native projection declined this source.
     *
     * @return list<Token>|null
     */
    private function lexIndexed(string $source): ?array
    {
        $probe  = new DiagnosticBag();
        $tokens = [];

        foreach ($this->lexer->tokens(source: $source, bag: $probe, comments: $this->comments) as $token) {
            // A diagnostic commits us to replay. Stop this probe before
            // buffering the suffix that the streaming lexer will read again.
            if (\count($tokens) === self::MAX_INDEXED_TOKENS || !$probe->isEmpty()) {
                return null;
            }

            if ($this->comments->pending !== []) {
                $this->comments->attachPending(\count($tokens));
            }

            $tokens[] = $token;
        }

        return $tokens;
    }

    /**
     * @param \Generator<int, Token, mixed, void> $tokens
     * @return \Generator<int, Token, mixed, void>
     */
    private function timedTokens(\Generator $tokens): \Generator
    {
        $start = \hrtime(true);
        $index = 0;
        foreach ($tokens as $token) {
            $this->lexMs += self::elapsedMs($start);

            // The comments the lexer passed precede this token, which the
            // cursor buffers at $index: key them there before it can ask.
            if ($this->comments->pending !== []) {
                $this->comments->attachPending($index);
            }

            ++$index;
            yield $token;
            $start = \hrtime(true);
        }
        $this->lexMs += self::elapsedMs($start);
    }

    /**
     * @param array<string, float> $timings
     * @return array<string, float>
     */
    private function runSemantic(Node $ast, ParseConfig $config, array $timings, ?ResourceBudget $budget): array
    {
        $this->bag->clearCascade();

        if ($config->bind && $this->binder !== null) {
            $t0 = \hrtime(true);
            $symbols = $this->binder instanceof BudgetAwareBinder
                ? $this->binder->bind(ast: $ast, bag: $this->bag, budget: $budget)
                : $this->binder->bind($ast, $this->bag);
            $timings[PassKind::Bind->name] = self::elapsedMs($t0);
            $budget?->checkpoint($ast->span());

            if ($config->typeCheck && $this->typeChecker !== null) {
                $t0 = \hrtime(true);
                $this->checkTypes($ast, $symbols, $budget, $config->targetVersion);
                $timings[PassKind::TypeCheck->name] = self::elapsedMs($t0);
            }
        }

        return $timings;
    }

    private function checkTypes(Node $ast, SymbolTable $symbols, ?ResourceBudget $budget, PhpVersion $targetVersion): void
    {
        if ($this->typeChecker instanceof VersionAwareTypeChecker) {
            $this->typeChecker->checkForVersion(ast: $ast, symbols: $symbols, bag: $this->bag, context: new SemanticContext($targetVersion, $budget));

            return;
        }

        if ($this->typeChecker instanceof BudgetAwareTypeChecker) {
            $this->typeChecker->check(ast: $ast, symbols: $symbols, bag: $this->bag, budget: $budget);

            return;
        }

        $this->typeChecker?->check(ast: $ast, symbols: $symbols, bag: $this->bag);
    }

    // ── StatementContext (used by the Pratt engine) ──────────────────────

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseBlockStatement(TokenCursor $cursor): Node
    {
        $before = $cursor->position;
        $open   = $cursor->expectHandle(TokenKind::LeftBrace);

        if ($cursor->position === $before) {
            return new ErrorNode($cursor->spanOf($open), "Expected '{'", DiagnosticCode::UNEXPECTED_TOKEN, [TokenKind::LeftBrace]);
        }

        $statements = $this->parseStatementsUntil($cursor, self::BLOCK_END);

        return new BlockNode($statements, $cursor->joinExpect($open, TokenKind::RightBrace));
    }

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseParameterList(TokenCursor $cursor): array
    {
        $before = $cursor->position;
        $cursor->expectKind(TokenKind::LeftParen);

        if ($cursor->position === $before) {
            return [];
        }

        $params    = [];
        $defaults  = []; // the parameters with a default: only they can be deprecated
        $kinds     = $cursor->kinds;

        while (true) {
            $kind = $kinds[$cursor->position] ?? $cursor->tokenKind();

            if ($kind->name === 'RightParen' || $kind->name === 'Eof') {
                break;
            }

            $before   = $cursor->position;
            $param    = $this->parseParameter($cursor);
            $params[] = $param;

            if ($param->default_() !== null) {
                $defaults[] = $param;
            }

            $next = $kinds[$cursor->position] ?? $cursor->tokenKind();

            if ($next->name !== 'Comma') {
                break;
            }

            $cursor->advance();

            if ($cursor->position === $before) {
                break;
            }
        }

        $cursor->expectKind(TokenKind::RightParen);

        if ($defaults !== []) {
            $this->deprecations->noteParameters($params);
        }

        return $params;
    }

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseTypeDeclaration(TokenCursor $cursor): Node
    {
        // A lone type atom, the usual declaration, built at once on a
        // columnar (unbudgeted) cursor: what parseTypeAtomAt() builds once
        // parseIntersectionType() and the `|` loop find nothing to join.
        $kinds = $cursor->kinds;

        if ($kinds !== null && $this->depth < self::MAX_DEPTH) {
            $position = $cursor->position;
            $nextName = isset($kinds[$position + 1]) ? $kinds[$position + 1]->name : 'Eof';

            if ($nextName !== 'Pipe' && $nextName !== 'Ampersand' && isset($kinds[$position]) && TokenClass::isType($kinds[$position])) {
                $type = new TypeNode($cursor->lexemes[$position], false, false, false, [], $cursor->consumeSpan());
                $this->deprecations->noteTypeName($type, $this->namespace);

                return $type;
            }
        }

        return $this->parseTypeUnion($cursor);
    }

    /** A nullable type, or intersections joined by `|` (one atom included). */
    private function parseTypeUnion(TokenCursor $cursor): Node
    {
        $start = $cursor->currentHandle();

        if ($cursor->accept(TokenKind::Question)) {
            $inner = $this->parseTypeAtom($cursor);

            return new TypeNode(self::typeText($inner), true, false, false, [], $cursor->join($start, $inner->extent()));
        }

        $parts = [$this->parseIntersectionType($cursor)];

        while ($cursor->accept(TokenKind::Pipe)) {
            $parts[] = $this->parseIntersectionType($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = \implode('|', \array_map(self::typeText(...), $parts));

        return new TypeNode($text, false, true, false, $parts, $cursor->join($start, $parts[\count($parts) - 1]->extent()));
    }

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseAttributeGroups(TokenCursor $cursor): array
    {
        if (isset($cursor->kinds[$cursor->position]) && $cursor->kinds[$cursor->position]->name !== 'AttributeStart') {
            return [];
        }

        $groups = [];

        while ($cursor->check(TokenKind::AttributeStart)) {
            $groups[] = $this->parseAttributeGroup($cursor);
        }

        return $groups;
    }

    /** One `#[…]` group, from its opening token. */
    private function parseAttributeGroup(TokenCursor $cursor): AttributeGroupNode
    {
        $openSpan = $cursor->consumeHandle();
        $attrs    = [];

        while (!$cursor->check(TokenKind::RightBracket) && !$cursor->isAtEnd()) {
            $name = $this->expr->parseClassName($cursor);
            $args = [];
            $end  = $name->span();

            if ($cursor->accept(TokenKind::LeftParen)) {
                $args = $this->expr->parseAttributeArguments($cursor);
                $end  = $cursor->expectSpan(TokenKind::RightParen);
            }

            $attrs[] = new AttributeNode($name instanceof NameNode ? $name->name() : '', $args, Span::merge($name->extent(), $end));

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        return new AttributeGroupNode($attrs, $cursor->joinExpect($openSpan, TokenKind::RightBracket));
    }

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseClassBody(TokenCursor $cursor): array
    {
        $before = $cursor->position;
        $cursor->expectKind(TokenKind::LeftBrace);

        if ($cursor->position === $before) {
            return [];
        }

        $members = [];
        $kinds   = $cursor->kinds;

        while (true) {
            $kind = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

            if ($kind->name === 'RightBrace' || $kind->name === 'Eof') {
                break;
            }

            $before = $cursor->position;

            foreach ($this->parseClassMember($cursor) as $member) {
                $members[] = $member;
            }

            if ($cursor->position === $before) {
                $this->skipUnexpected($cursor);
            }
        }

        $cursor->expectKind(TokenKind::RightBrace);

        return $members;
    }

    // ── Program and statement dispatch ───────────────────────────────────

    private function parseProgram(TokenCursor $cursor): Node
    {
        $statements = $this->parseStatementsUntil($cursor);

        $span = $statements !== []
            ? Span::merge($statements[0]->span(), $statements[\count($statements) - 1]->span())
            : Span::zero();

        return new BlockNode($statements, $span);
    }

    /**
     * @param list<TokenKind> $terminators
     * @return list<Node>
     */
    private function parseStatementsUntil(TokenCursor $cursor, array $terminators = []): array
    {
        $kinds = $cursor->kinds;

        if ($kinds === null) {
            return $this->parseStatementsUntilStreamed($cursor, $terminators);
        }

        $statements = [];
        $count      = \count($terminators);
        $only       = $count === 1 ? $terminators[0] : null;

        while (isset($kinds[$cursor->position])) {
            $kind = $kinds[$cursor->position];

            if ($kind->name === 'Eof' || $kind === $only || ($count > 1 && \in_array(needle: $kind, haystack: $terminators, strict: true))) {
                break;
            }

            $statement = $this->parseStatement($cursor);

            if ($statement !== null) {
                $statements[] = $this->emptyStatement ? $this->afterEmptyStatement($statement) : $statement;
            }
        }

        return $statements;
    }

    /**
     * @param list<TokenKind> $terminators
     * @return list<Node>
     */
    private function parseStatementsUntilStreamed(TokenCursor $cursor, array $terminators): array
    {
        $statements = [];

        while ($cursor->tokenKind() !== TokenKind::Eof && !\in_array(needle: $cursor->tokenKind(), haystack: $terminators, strict: true)) {
            $statement = $this->parseStatement($cursor);

            if ($statement !== null) {
                $statements[] = $this->emptyStatement ? $this->afterEmptyStatement($statement) : $statement;
            }
        }

        return $statements;
    }

    private function parseStatement(TokenCursor $cursor): ?Node
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        if ($budget !== null) {
            $budget->enter($cursor->previousSpan());
        }
        // No finally block restores the depth: one keeps the tracing JIT out
        // of every frame that reaches it, and parseSyntax() resets the depth
        // an aborted parse leaves (ADR-022).
        ++$this->depth;
        $before = $cursor->position;
        $node   = $this->dispatchStatement($cursor);

        // Forward-progress guarantee: a statement that consumed nothing
        // would loop forever. The token was already diagnosed.
        if ($cursor->position === $before && !$cursor->isAtEnd()) {
            $cursor->advance();
        }

        // A `&` operand, an append or a list() the statement left untaken,
        // or an error a destructuring held (ADR-016).
        if ($this->writes->pending !== [] || $this->writes->held !== []) {
            $this->writes->settle($cursor);
        }

        // No construct inside a statement starts at its first token, so
        // its comments are still there, keyed by that token's index.
        if ($node !== null && isset($this->comments->byToken[$before])) {
            $node = $node->withAttribute('comments', $this->comments->take($before));
        }


        --$this->depth;
        if ($budget !== null) {
            $budget->observe($node);
            $budget->leave();
        }

        return $node;
    }

    private function dispatchStatement(TokenCursor $cursor): ?Node
    {
        $kinds = $cursor->kinds;
        $pos   = $cursor->position;
        $kind  = isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind();
        $next  = isset($kinds[$pos + 1]) ? $kinds[$pos + 1] : $cursor->peekKind(1);

        return match ($kind->name) {
            'OpenTag', 'OpenTagShort' => $this->skipTag($cursor),
            'CloseTag'       => $this->skipCloseTag($cursor),
            'InlineHtml'     => new InlineHtmlNode($cursor->rereadLexeme(), $cursor->consumeSpan()),
            'OpenTagWithEcho' => $this->parseEcho($cursor),
            'Semicolon'      => new NopNode($cursor->consumeSpan()),
            'LeftBrace'      => $this->parseBlockStatement($cursor),
            'RightBrace', 'RightParen', 'RightBracket'
                                      => $this->skipUnexpected($cursor),
            'AttributeStart' => $this->parseAttributedStatement($cursor),
            'KwNamespace'    => $next === TokenKind::Backslash
                ? $this->parseExpressionStatement($cursor)
                : $this->parseNamespace($cursor),
            'KwUse'          => $this->parseUse($cursor),
            'KwConst'        => $this->parseConst($cursor),
            'KwFunction'     => $this->isFunctionDeclaration($cursor)
                ? $this->parseFunctionDeclaration($cursor, [])
                : $this->parseExpressionStatement($cursor),
            'KwAbstract', 'KwFinal', 'KwClass',
            'KwInterface', 'KwTrait'
                                      => $this->parseClassLike($cursor, []),
            'KwReadonly'     => \in_array(needle: $next, haystack: self::READONLY_CLASS, strict: true)
                ? $this->parseClassLike($cursor, [])
                : $this->parseExpressionStatement($cursor),
            'KwEnum'         => $this->isEnumDeclaration($cursor)
                ? $this->parseClassLike($cursor, [])
                : $this->parseExpressionStatement($cursor),
            'KwIf'           => $this->parseIf($cursor),
            'KwWhile'        => $this->parseWhile($cursor),
            'KwDo'           => $this->parseDoWhile($cursor),
            'KwFor'          => $this->parseFor($cursor),
            'KwForeach'      => $this->parseForeach($cursor),
            'KwSwitch'       => $this->parseSwitch($cursor),
            'KwBreak', 'KwContinue' => $this->parseBreakContinue($cursor),
            'KwReturn'       => $this->parseReturn($cursor),
            'KwEcho'         => $this->parseEcho($cursor),
            'KwTry'          => $this->parseTry($cursor),
            'KwThrow'        => $this->parseThrow($cursor),
            'KwGoto'         => $this->parseGoto($cursor),
            'KwDeclare'      => $this->parseDeclare($cursor),
            'KwUnset'        => $this->parseUnset($cursor),
            'KwGlobal'       => $this->parseGlobal($cursor),
            'KwStatic'       => $next === TokenKind::Variable
                ? $this->parseStaticVariables($cursor)
                : $this->parseExpressionStatement($cursor),
            'Identifier'     => $this->parseNamedStatement($cursor, $next),
            default                   => $this->parseExpressionStatement($cursor),
        };
    }

    /** A statement that starts with a name: a label, `__halt_compiler()` or an expression. */
    private function parseNamedStatement(TokenCursor $cursor, TokenKind $next): Node
    {
        return match (true) {
            $next === TokenKind::Colon => $this->parseLabel($cursor),
            $next === TokenKind::LeftParen && self::isHaltCompiler($cursor->rereadLexeme()) => $this->parseHaltCompiler($cursor),
            default => $this->parseExpressionStatement($cursor),
        };
    }

    private static function isHaltCompiler(string $lexeme): bool
    {
        return \strcasecmp($lexeme, '__halt_compiler') === 0;
    }

    /**
     * `__halt_compiler();` or `__halt_compiler() ?>`: both lexers end the
     * source there, and the rest, the data, comes as one InlineHtml token.
     */
    private function parseHaltCompiler(TokenCursor $cursor): Node
    {
        // In a braced namespace, the `}` that would close it is data: Zend
        // reports the unclosed brace, and so does the parser.
        $this->reportOutsideTopLevel($cursor, '__HALT_COMPILER() can only be used from the outermost scope');
        $this->halted = true;
        $start = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $cursor->expectKind(TokenKind::RightParen);

        if (!$cursor->accept(TokenKind::CloseTag)) {
            $this->endStatement($cursor);
        }

        $span      = $cursor->joinPrevious($start);
        $remaining = $cursor->check(TokenKind::InlineHtml) ? $cursor->consumeLexeme() : '';

        return new HaltCompilerNode($remaining, $span);
    }

    /**
     * Zend takes `__halt_compiler` as a statement of the outermost scope and
     * nowhere else: not as an operand, a constant, a class or a label. The
     * lexers end the source there, so one that parseHaltCompiler() did not
     * read was taken for a name. After an earlier error, where Zend stops,
     * recovery may have skipped the statement: nothing is reported then.
     */
    private function reportMisplacedHalt(TokenCursor $cursor): void
    {
        // Columns come from the native stream, tokens from PhpLexer
        $halt = $cursor->kinds === null ? $this->lexer->halt : $this->native->halt;

        if ($halt === null || $this->halted) {
            return;
        }

        $span = $cursor->spanOf($halt);

        if (\array_any($this->bag->errors(), static fn(Diagnostic $error): bool => $error->span->startOffset <= $span->startOffset)) {
            return;
        }

        $this->bag->clearCascade();
        $this->bag->insert(new Diagnostic(
            code: DiagnosticCode::UNEXPECTED_TOKEN,
            severity: Severity::Error,
            pass: PassKind::Parse,
            message: "Unexpected '__halt_compiler': it is a statement of the outermost scope",
            span: $span,
        ), $span->startOffset);
    }

    /** Reports $message at the cursor unless the statement there is a top statement. */
    private function reportOutsideTopLevel(TokenCursor $cursor, string $message): void
    {
        if ($this->depth !== $this->topDepth) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: $message, span: $cursor->currentSpan());
        }
    }

    private function parseExpressionStatement(TokenCursor $cursor): Node
    {
        $expr = $this->parseDiscardableExpression($cursor);
        $this->endStatement($cursor);

        return new ExpressionStmtNode($expr, $expr === $this->expr->group ? $expr->extent() : $expr->span());
    }

    /** `;`, or an implicit terminator before `?>` / end of file. */
    private function endStatement(TokenCursor $cursor): void
    {
        $kinds = $cursor->kinds;
        $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();
        $name  = $kind->name;

        if ($name === 'Semicolon') {
            $cursor->advance();

            return;
        }

        if ($name === 'CloseTag' || $name === 'Eof') {
            return;
        }

        $this->recovery->recover(cursor: $cursor, bag: $this->bag, code: DiagnosticCode::MISSING_SEMICOLON, expected: [TokenKind::Semicolon]);

        if (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind())->name === 'Semicolon') {
            $cursor->advance();
        }
    }

    // ── Control structures ───────────────────────────────────────────────

    /**
     * Body of if/while/for/foreach: one statement (a block included) or,
     * when $altTerminators is given and ":" follows, the alternative
     * syntax up to one of those keywords.
     */
    /** @param list<TokenKind> $altTerminators */
    private function parseBody(TokenCursor $cursor, array $altTerminators = []): Node
    {
        if ($altTerminators !== [] && $cursor->check(TokenKind::Colon)) {
            $colonSpan      = $cursor->consumeHandle();
            $statements = $this->parseStatementsUntil($cursor, $altTerminators);
            $end        = $statements !== [] ? $statements[\count($statements) - 1]->span() : $cursor->spanOf($colonSpan);

            return (new BlockNode($statements, $cursor->join($colonSpan, $end)))->withAttribute('alternativeSyntax', true);
        }

        return $this->parseStatement($cursor) ?? new NopNode($cursor->previousSpan());
    }

    private function parseCondition(TokenCursor $cursor): Node
    {
        $cursor->expectKind(TokenKind::LeftParen);
        $condition = $this->expr->parse($cursor);
        $cursor->expectKind(TokenKind::RightParen);

        return $condition;
    }

    private function parseIf(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $condition = $this->parseCondition($cursor);
        $kinds     = $cursor->kinds;
        $isAlt     = (isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind())->name === 'Colon';
        $then      = $this->parseBody($cursor, self::IF_ALT_END);
        $elseIfs   = [];
        $else      = null;

        while ((isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind())->name === 'KwElseif') {
            $keywordSpan = $cursor->consumeHandle();
            $elseCond    = $this->parseCondition($cursor);
            $elseBody    = $this->parseBody($cursor, self::IF_ALT_END);
            $elseIfs[]   = new IfNode($elseCond, $elseBody, [], null, $cursor->join($keywordSpan, $elseBody->extent()));
        }

        if ((isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind())->name === 'KwElse' && $cursor->step()) {
            // `else if (…)` (two words) parses as an else whose body is an if
            $else = $this->parseBody($cursor, self::ENDIF_END);
        }

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndIf);
            $this->endStatement($cursor);
        }

        return new IfNode($condition, $then, $elseIfs, $else, $cursor->joinPrevious($tokenSpan));
    }

    private function parseWhile(TokenCursor $cursor): Node
    {
        $tokenSpan     = $cursor->consumeHandle();
        $condition = $this->parseCondition($cursor);
        $isAlt     = $cursor->check(TokenKind::Colon);
        $body      = $this->parseBody($cursor, [TokenKind::KwEndWhile]);

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndWhile);
            $this->endStatement($cursor);
        }

        return new WhileNode($condition, $body, $cursor->joinPrevious($tokenSpan));
    }

    private function parseDoWhile(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $body  = $this->parseStatement($cursor) ?? new NopNode($cursor->spanOf($tokenSpan));
        $cursor->expectKind(TokenKind::KwWhile);
        $condition = $this->parseCondition($cursor);
        $this->endStatement($cursor);

        return new DoWhileNode($body, $condition, $cursor->joinPrevious($tokenSpan));
    }

    private function parseFor(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $init = $this->parseExpressionList($cursor, TokenKind::Semicolon, true);
        $cursor->expectKind(TokenKind::Semicolon);
        $condition = $this->parseExpressionList($cursor, TokenKind::Semicolon, true);
        $this->checkForCondition($condition);
        $cursor->expectKind(TokenKind::Semicolon);
        $step = $this->parseExpressionList($cursor, TokenKind::RightParen, true);
        $cursor->expectKind(TokenKind::RightParen);

        $isAlt = $cursor->check(TokenKind::Colon);
        $body  = $this->parseBody($cursor, [TokenKind::KwEndFor]);

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndFor);
            $this->endStatement($cursor);
        }

        return new ForStmtNode($init, $condition, $step, $body, $cursor->joinPrevious($tokenSpan));
    }

    /** @param list<Node> $condition */
    private function checkForCondition(array $condition): void
    {
        if ($condition === []) {
            return;
        }

        $last = $condition[\array_key_last($condition)];

        if ($last instanceof CastNode && $last->castKind() === TokenKind::CastVoid) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Cannot use (void) as the final for-loop condition', span: $last->span());
        }
    }

    private function parseForeach(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $iterable = $this->expr->parse($cursor);
        $cursor->expectKind(TokenKind::KwAs);

        $value = $this->expr->parseTarget($cursor);
        $key   = null;

        if ($cursor->accept(TokenKind::DoubleArrow)) {
            $key   = $value;
            $value = $this->expr->parseTarget($cursor);
        }

        $this->writes->checkForeach(key: $key, value: $value, cursor: $cursor);
        $cursor->expectKind(TokenKind::RightParen);
        $isAlt = $cursor->check(TokenKind::Colon);
        $body  = $this->parseBody($cursor, [TokenKind::KwEndForeach]);

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndForeach);
            $this->endStatement($cursor);
        }

        return new ForEachNode($iterable, $key, $value, $body, $cursor->joinPrevious($tokenSpan));
    }

    private function parseSwitch(TokenCursor $cursor): Node
    {
        $tokenSpan   = $cursor->consumeHandle();
        $subject = $this->parseCondition($cursor);
        $isAlt   = $cursor->accept(TokenKind::Colon);

        if (!$isAlt) {
            $cursor->expectKind(TokenKind::LeftBrace);
        }

        $end = $isAlt ? TokenKind::KwEndSwitch : TokenKind::RightBrace;
        $cursor->accept(TokenKind::Semicolon); // legacy `switch ($x) {;`
        $cases = [];

        while (!$cursor->check($end) && !$cursor->isAtEnd()) {
            $first     = $cursor->position;
            $caseStart = $cursor->currentHandle();

            if ($cursor->accept(TokenKind::KwDefault)) {
                $test = null;
            } elseif ($cursor->accept(TokenKind::KwCase)) {
                $test = $this->expr->parse($cursor);
            } else {
                $this->skipUnexpected($cursor);

                continue;
            }

            // `case X:` or the legacy `case X;`, deprecated since PHP 8.5
            if (!$cursor->accept(TokenKind::Colon)) {
                $this->parseCaseSemicolon($cursor);
            }

            $body    = $this->parseStatementsUntil($cursor, [TokenKind::KwCase, TokenKind::KwDefault, $end]);
            $cases[] = self::withComments(new SwitchCaseNode($test, $body, $cursor->joinPrevious($caseStart)), $this->comments->take($first));
        }

        $cursor->expectKind($end);

        if ($isAlt) {
            $this->endStatement($cursor);
        }

        return new SwitchNode($subject, $cases, $cursor->joinPrevious($tokenSpan));
    }

    private function parseBreakContinue(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $depth = $this->atStatementEnd($cursor) ? null : $this->expr->parse($cursor);
        $this->endStatement($cursor);
        $span = $cursor->joinPrevious($token->span);

        return $token->kind === TokenKind::KwBreak ? new BreakNode($depth, $span) : new ContinueNode($depth, $span);
    }

    private function parseReturn(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $value     = null;

        if (!$this->atStatementEnd($cursor)) {
            $value = $this->expr->parse($cursor);

            // A by-reference function returns a variable as it writes one (zend_compile_return()).
            if ($this->writes->returnsRef) {
                $this->writes->returnedByReference($value);
            }
        }

        $this->endStatement($cursor);
        $node = new ReturnNode($value, $cursor->joinPrevious($tokenSpan));

        if ($value !== null && $this->deprecations->structor !== null) {
            $this->deprecations->noteReturn($node);
        }

        return $node;
    }

    private function parseEcho(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $exprs = [$this->expr->parse($cursor)];

        while ($cursor->accept(TokenKind::Comma)) {
            $exprs[] = $this->expr->parse($cursor);
        }

        $this->endStatement($cursor);

        return new EchoNode($exprs, $cursor->joinPrevious($tokenSpan));
    }

    private function parseTry(TokenCursor $cursor): Node
    {
        $tokenSpan   = $cursor->consumeHandle();
        $try     = $this->parseBlockStatement($cursor);
        $catches = [];

        while ($cursor->check(TokenKind::KwCatch)) {
            $keyword = $cursor->consume();
            $cursor->expectKind(TokenKind::LeftParen);
            $types = [$this->parseCatchType($cursor)];

            while ($cursor->accept(TokenKind::Pipe)) {
                $types[] = $this->parseCatchType($cursor);
            }

            // PHP 8.0: the variable is optional (`catch (E)`)
            $variable = $cursor->check(TokenKind::Variable) ? $cursor->consumeLexeme() : null;
            $cursor->expectKind(TokenKind::RightParen);
            $body      = $this->parseBlockStatement($cursor);
            $catches[] = new CatchNode($types, $variable, $body, Span::merge($keyword->span, $body->extent()));
        }

        $finally = null;

        if ($cursor->check(TokenKind::KwFinally)) {
            $keyword = $cursor->consume();
            $body    = $this->parseBlockStatement($cursor);
            $finally = new FinallyNode($body, Span::merge($keyword->span, $body->span()));
            $this->deprecations->noteFinally($body);
        }

        return new TryCatchNode($try, $catches, $finally, $cursor->joinPrevious($tokenSpan));
    }

    /** The separator of a case that is no colon: a deprecated semicolon, or a missing colon. */
    private function parseCaseSemicolon(TokenCursor $cursor): void
    {
        if ($cursor->accept(TokenKind::Semicolon)) {
            $this->deprecations->noteCaseSemicolon($cursor->previousSpan());
        } else {
            $cursor->expectKind(TokenKind::Colon);
        }
    }

    private function parseThrow(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $expr  = $this->expr->parse($cursor);
        $this->endStatement($cursor);

        return new ThrowNode($expr, $cursor->joinPrevious($tokenSpan));
    }

    private function parseGoto(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $label = $this->expr->parseName($cursor);
        $this->endStatement($cursor);

        return new GotoNode($label, $cursor->joinPrevious($tokenSpan));
    }

    private function parseLabel(TokenCursor $cursor): Node
    {
        $name = $cursor->consume();
        $cursor->advance(); // :

        return new LabelNode($name->lexeme, $name->span);
    }

    private function parseDeclare(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $directives = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $key = $cursor->current();

            if ($key->kind !== TokenKind::Identifier) {
                $cursor->expectKind(TokenKind::Identifier);

                break;
            }

            $cursor->advance();
            $cursor->expectKind(TokenKind::Assign);
            $directives[$key->lexeme] = $this->expr->parse($cursor);

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }

            if ($cursor->check(TokenKind::RightParen)) {
                $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Trailing comma is not allowed in declare()', span: $cursor->previousSpan());
            }
        }

        // A list that was not closed leaves the cursor inside it, not at a body
        $closed = $cursor->check(TokenKind::RightParen);
        $cursor->expectKind(TokenKind::RightParen);
        $this->checkEncoding($directives);
        $statements = $this->parseDeclareBody($cursor, $closed && !self::isStrictTypes($directives));

        return new DeclareNode($directives, $statements ?? [], $cursor->joinPrevious($tokenSpan), $statements !== null);
    }

    /**
     * The statements a declare applies to: a block, the alternative syntax
     * or, when $unbraced is allowed, one statement; null when it has none.
     *
     * @return list<Node>|null
     */
    private function parseDeclareBody(TokenCursor $cursor, bool $unbraced): ?array
    {
        if ($cursor->check(TokenKind::LeftBrace)) {
            $block = $this->parseBlockStatement($cursor);

            return $block instanceof BlockNode ? $block->statements() : [];
        }

        if ($cursor->accept(TokenKind::Colon)) {
            $statements = $this->parseStatementsUntil($cursor, [TokenKind::KwEndDeclare]);
            $cursor->expectKind(TokenKind::KwEndDeclare);
            $this->endStatement($cursor);

            return $statements;
        }

        if ($unbraced && $this->startsStatement($cursor)) {
            $statement = $this->parseStatement($cursor);

            return $statement === null ? [] : [$statement];
        }

        $this->endStatement($cursor);

        return null;
    }

    /**
     * Zend refuses a body after `strict_types`, whatever it is. A statement
     * there is the next one, after a `;` the author forgot.
     *
     * @param array<string, Node> $directives
     */
    private static function isStrictTypes(array $directives): bool
    {
        return \array_any($directives, static fn(Node $value, string $name): bool => \strcasecmp($name, 'strict_types') === 0);
    }

    /**
     * Whether Zend's `statement` starts at the cursor. It holds no
     * declaration: before one, the `;` of the declare was forgotten.
     */
    private function startsStatement(TokenCursor $cursor): bool
    {
        $kind = $cursor->kind();

        return match ($kind->name) {
            'KwNamespace'    => $cursor->peekKind(1) === TokenKind::Backslash,
            'KwFunction'     => !$this->isFunctionDeclaration($cursor),
            'KwReadonly'     => !\in_array(needle: $cursor->peekKind(1), haystack: self::READONLY_CLASS, strict: true),
            'KwEnum'         => !$this->isEnumDeclaration($cursor),
            'Identifier'     => !self::isHaltCompiler($cursor->rereadLexeme()),
            'AttributeStart' => self::isAttributedExpression($cursor),
            default          => isset(self::STATEMENT_START[$kind->name]) || TokenClass::startsOperand($kind),
        };
    }

    /** Whether what follows the attribute groups at the cursor is a closure, and not a declaration. */
    private static function isAttributedExpression(TokenCursor $cursor): bool
    {
        $next = self::pastAttributes($cursor);
        $kind = $cursor->peekKind($next);

        if ($kind === TokenKind::KwStatic) {
            $kind = $cursor->peekKind(++$next);
        }

        $name = $next + ($cursor->peekKind($next + 1) === TokenKind::Ampersand ? 2 : 1);

        return $kind === TokenKind::KwFn || ($kind === TokenKind::KwFunction && $cursor->peekKind($name) === TokenKind::LeftParen);
    }

    /** How far the first token past the attribute groups at the cursor is. */
    private static function pastAttributes(TokenCursor $cursor): int
    {
        $ahead = 0;
        $open  = 0;

        do {
            $kind  = $cursor->peekKind($ahead++);
            $open += match ($kind) {
                TokenKind::AttributeStart, TokenKind::LeftBracket => 1,
                TokenKind::RightBracket                           => -1,
                default                                           => 0,
            };
        } while ($kind !== TokenKind::Eof && ($open > 0 || $cursor->peekKind($ahead) === TokenKind::AttributeStart));

        return $ahead;
    }

    /**
     * Zend checks the `encoding` of a declare as it parses it, before its
     * body (zend_handle_encoding_declaration()): a value that is not a
     * literal stops the parse with a compile error.
     *
     * @param array<string, Node> $directives
     */
    private function checkEncoding(array $directives): void
    {
        // The usual declare, `strict_types` alone, has no encoding to check.
        if (isset($directives['strict_types']) && \count($directives) === 1) {
            return;
        }

        foreach ($directives as $name => $value) {
            if (\strtolower($name) === 'encoding' && ConstantExpressionRules::parsedType($value) === null) {
                $this->bag->error(code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE, pass: PassKind::Parse, message: 'Encoding must be a literal', span: $value->span());

                return;
            }
        }
    }

    private function parseUnset(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $vars = $this->parseExpressionList($cursor, TokenKind::RightParen);
        $cursor->expectKind(TokenKind::RightParen);
        $this->endStatement($cursor);

        foreach ($vars as $var) {
            $this->writes->checkUnset($var, $cursor);
        }

        return new UnsetNode($vars, $cursor->joinPrevious($tokenSpan));
    }

    private function parseGlobal(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        foreach ($vars as $var) {
            $this->writes->checkGlobal($var, $cursor);
        }

        return new GlobalNode($vars, $cursor->joinPrevious($tokenSpan));
    }

    private function parseStaticVariables(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        foreach ($vars as $var) {
            $this->writes->checkStatic($var, $cursor);
        }

        return new StaticVarNode(\array_map(self::staticVariable(...), $vars), $cursor->joinPrevious($tokenSpan));
    }

    private static function staticVariable(Node $item): Node
    {
        if ($item instanceof VariableNode) {
            return new StaticVariableNode($item, null, $item->extent());
        }

        if ($item instanceof AssignNode && $item->operator() === TokenKind::Assign) {
            $target = $item->target();

            if ($target instanceof VariableNode) {
                return new StaticVariableNode($target, $item->value(), $item->extent());
            }
        }

        return $item;
    }

    /**
     * A class a catch takes. Zend's grammar reads `static`, `self` and
     * `parent` there (class_name); zend_compile_try() refuses them.
     */
    private function parseCatchType(TokenCursor $cursor): Node
    {
        return $this->parseClassReference($cursor, 'Bad class name in the catch statement');
    }

    /**
     * A class name where Zend's grammar reads `static`, `self` and `parent`
     * (class_name) and its compiler refuses them with $message, `%s` the
     * word as written (zend_resolve_const_class_name_reference()).
     */
    private function parseClassReference(TokenCursor $cursor, string $message): Node
    {
        $kind = $cursor->kind();

        if ($kind !== TokenKind::KwStatic && $kind !== TokenKind::KwSelf && $kind !== TokenKind::KwParent) {
            return $this->expr->parseClassName($cursor);
        }

        $lexeme = $cursor->rereadLexeme();
        $name   = new NameNode($lexeme, $cursor->consumeSpan());
        $this->bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::Parse, message: \sprintf($message, $lexeme), span: $name->span());

        return $name;
    }

    // ── Namespaces, imports and constants ────────────────────────────────

    private function parseNamespace(TokenCursor $cursor): Node
    {
        $this->reportOutsideTopLevel($cursor, 'A namespace declaration is only allowed at the top level');

        $keyword   = $cursor->currentSpan();
        $tokenSpan = $cursor->consumeHandle();
        $name      = $this->parseNamespaceName($cursor);

        $statements      = [];
        $braced          = $cursor->check(TokenKind::LeftBrace);

        // zend_compile_namespace(): inside a braced namespace, one without braces mixes the two syntaxes.
        if ($this->topDepth !== 1) {
            $message = $braced ? 'Namespace declarations cannot be nested' : 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations';
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: $message, span: $keyword);
        }
        $this->namespace = $name ?? '';
        $this->deprecations->enterNamespace($this->namespace);

        if ($braced) {
            // The body's statements are top statements.
            $outer           = $this->topDepth;
            $this->topDepth  = $this->depth + 1;
            $block           = $this->parseBlockStatement($cursor);
            $this->topDepth  = $outer;
            $statements      = $block instanceof BlockNode ? $block->statements() : [];
            $this->namespace = '';
        } else {
            $this->endStatement($cursor);
        }

        $node = new NamespaceNode($name, $statements, $cursor->joinPrevious($tokenSpan));

        return $braced ? $node->withAttribute('bracedNamespace', true) : $node;
    }

    /**
     * The name of a namespace declaration, null if it has none. Only a
     * braced body goes without one, and neither `\A` nor `namespace\A`
     * names a namespace being declared (Zend: namespace_declaration_name).
     */
    private function parseNamespaceName(TokenCursor $cursor): ?string
    {
        $kind   = $cursor->kind();
        $lexeme = $cursor->rereadLexeme();
        $named  = TokenClass::isName($kind, $lexeme);
        $wrong  = $named ? $kind === TokenKind::FullyQualifiedName || TokenClass::isRelativeName($lexeme) : !$cursor->check(TokenKind::LeftBrace);

        if ($wrong) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected namespace name, got '{$cursor->lexeme()}'", span: $cursor->currentSpan());
        }

        return $named ? \ltrim($cursor->consumeLexeme(), '\\') : null;
    }

    /** `use A;` `use A, B as C;` `use function f;` `use A\{B, function c};` */
    private function parseUse(TokenCursor $cursor): Node
    {
        $this->reportOutsideTopLevel($cursor, "A 'use' import is only allowed at the top level");
        $tokenSpan  = $cursor->consumeHandle();
        $typed  = $this->parseUseType($cursor);
        $type   = $typed ?? 'class';
        $uses   = [];
        $prefix = '';

        do {
            $kind   = $cursor->kind();
            $lexeme = $cursor->rereadLexeme();

            if (!TokenClass::isName($kind, $lexeme)) {
                $cursor->expectKind(TokenKind::Identifier);

                break;
            }

            $nameSpan = $cursor->consumeHandle();
            $name     = \ltrim($lexeme, '\\');

            $group = $this->groupPrefix($cursor, $name);

            if ($group !== null) {
                $prefix = $group;
                array_push($uses, ...$this->parseGroupUseItems($cursor, $prefix, $type, $typed !== null));

                break;
            }

            $alias  = $this->parseUseAlias($cursor);
            $use    = new UseNode($name, $alias, $type, $cursor->joinPrevious($nameSpan));
            $uses[] = $use;
            $bound  = self::boundName($name, $alias);
            $this->deprecations->import($use, $bound);

            if (isset(Deprecations::ALIASES[$type][\strtolower($bound)])) {
                $this->deprecations->noteUse($use, $bound);
            }
        } while ($cursor->accept(TokenKind::Comma));

        $this->endStatement($cursor);
        $span = $cursor->joinPrevious($tokenSpan);

        if ($prefix === '' && \count($uses) === 1) {
            return $uses[0];
        }

        return new UseGroupNode($prefix, $uses, $span);
    }

    /**
     * The prefix of `use A\B\{…}` when $name opens a group, its brace
     * consumed; the separator may stand apart from the name: `use A\B \{…}`.
     */
    private function groupPrefix(TokenCursor $cursor, string $name): ?string
    {
        if (!\str_ends_with($name, '\\') && $cursor->peekKind(1) === TokenKind::LeftBrace && $cursor->rereadLexeme() === '\\') {
            $cursor->advance();
            $name .= '\\';
        }

        return \str_ends_with($name, '\\') && $cursor->accept(TokenKind::LeftBrace) ? $name : null;
    }

    /**
     * The items between the braces of `use Prefix\{A, B as C, function f}`,
     * then the closing brace.
     *
     * @return list<UseNode>
     */
    private function parseGroupUseItems(TokenCursor $cursor, string $prefix, string $type, bool $typed): array
    {
        $uses = [];

        // The first item at least; a typed group types its items itself.
        while ((!$cursor->check(TokenKind::RightBrace) || $uses === []) && !$cursor->isAtEnd()) {
            $use = $this->parseGroupUseItem($cursor, $prefix, $typed ? $type : ($this->parseUseType($cursor) ?? $type));

            if ($use === null) {
                break;
            }

            $uses[] = $use;

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        $cursor->expectKind(TokenKind::RightBrace);

        return $uses;
    }

    /**
     * One item of a group use: a name relative to the group's $prefix,
     * neither fully qualified nor `namespace\` relative (Zend:
     * unprefixed_use_declaration). Null once anything else is reported.
     */
    private function parseGroupUseItem(TokenCursor $cursor, string $prefix, string $type): ?UseNode
    {
        $kind = $cursor->kind();
        $item = $cursor->rereadLexeme();

        // namespace_name: a T_STRING (type names, `self` and `parent` too) or a qualified name.
        if (!(TokenClass::isConstantName($kind) || $kind === TokenKind::QualifiedName) || TokenClass::isRelativeName($item)) {
            $token = $cursor->reread();
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected name in group use, got '{$token->lexeme}'", span: $token->span);

            return null;
        }

        $itemSpan = $cursor->consumeHandle();
        $alias    = $this->parseUseAlias($cursor);
        $use      = new UseNode($prefix . $item, $alias, $type, $cursor->joinPrevious($itemSpan));
        $bound    = self::boundName($item, $alias);
        $this->deprecations->import($use, $bound);

        if (isset(Deprecations::ALIASES[$type][\strtolower($bound)])) {
            $this->deprecations->noteUse($use, $bound);
        }

        return $use;
    }

    /** The name an import of $name binds: its alias, else the last segment of $name. */
    private static function boundName(string $name, ?string $alias): string
    {
        $at = \strrpos($name, '\\');

        return $alias ?? ($at === false ? $name : \substr($name, $at + 1));
    }

    private function parseUseAlias(TokenCursor $cursor): ?string
    {
        if (!$cursor->accept(TokenKind::KwAs)) {
            return null;
        }

        // Zend's grammar takes a T_STRING: type names, `self` and `parent` too.
        return $this->declaredName($cursor, TokenClass::isConstantName($cursor->kind()), 'alias');
    }

    private function parseUseType(TokenCursor $cursor): ?string
    {
        if ($cursor->accept(TokenKind::KwFunction)) {
            return 'function';
        }

        if ($cursor->accept(TokenKind::KwConst)) {
            return 'const';
        }

        return null;
    }

    /** @param list<AttributeGroupNode> $groups PHP 8.5 attributes, which take one constant only */
    private function parseConst(TokenCursor $cursor, array $groups = []): Node
    {
        $this->reportOutsideTopLevel($cursor, "A 'const' declaration is only allowed at the top level");
        $tokenSpan     = $cursor->consumeHandle();
        $constants = [];

        do {
            // A plain name; class constants take reserved words too (parseClassConstants()).
            // One read, as the name alone took before: budget checkpoints stay put.
            $token = $cursor->consume();
            $name  = $token->lexeme;

            if (!TokenClass::isConstantName($token->kind)) {
                $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected identifier, got '{$name}'", span: $token->span);
            }

            $cursor->expectKind(TokenKind::Assign);
            $constants[$name] = $this->expr->parse($cursor);
        } while ($cursor->accept(TokenKind::Comma));

        $this->endStatement($cursor);
        $node = new ConstNode($constants, $cursor->joinPrevious($tokenSpan), $groups);

        if ($groups !== [] && \count($constants) > 1) {
            $this->bag->error(code: DiagnosticCode::INVALID_ATTRIBUTE_PLACEMENT, pass: PassKind::Parse, message: 'Cannot apply attributes to multiple constants at once', span: $node->span());
        }

        return $node;
    }

    // ── Functions and class-likes ────────────────────────────────────────

    private function parseAttributedStatement(TokenCursor $cursor): Node
    {
        $first  = $cursor->position;
        $groups = $this->parseAttributeGroups($cursor);

        // The comments past the groups go with those before them, which
        // parseStatement() attaches to the declaration.
        $this->comments->merge($cursor->position, $first);
        $kind = $cursor->kind();

        if ($kind === TokenKind::KwFunction && $this->isFunctionDeclaration($cursor)) {
            return $this->parseFunctionDeclaration($cursor, $groups);
        }

        if ($kind === TokenKind::KwConst) {
            return $this->parseConst($cursor, $groups);
        }

        if (\in_array(needle: $kind, haystack: [
            TokenKind::KwClass,
            TokenKind::KwInterface,
            TokenKind::KwTrait,
            TokenKind::KwEnum,
            TokenKind::KwAbstract,
            TokenKind::KwFinal,
            TokenKind::KwReadonly,
        ], strict: true)) {
            return $this->parseClassLike($cursor, $groups);
        }

        // `#[Pure] fn () => 1;` — attributes on a closure expression
        $expr = $this->expr->parseAttributedStatement(cursor: $cursor, kind: $kind, groups: $groups);
        $this->endStatement($cursor);

        return new ExpressionStmtNode($expr, $expr->extent());
    }

    private function isFunctionDeclaration(TokenCursor $cursor): bool
    {
        $offset = $cursor->peekKind(1) === TokenKind::Ampersand ? 2 : 1;

        return TokenClass::isLabel($cursor->peekLexeme($offset))
            && $cursor->peekKind($offset + 1) === TokenKind::LeftParen;
    }

    private function isEnumDeclaration(TokenCursor $cursor): bool
    {
        return TokenClass::isLabel($cursor->peekLexeme(1)) && $cursor->peekKind(2) !== TokenKind::LeftParen;
    }

    /** Consumes a declared name if $valid, otherwise reports and yields ''. */
    private function declaredName(TokenCursor $cursor, bool $valid, string $what): string
    {
        // One read of the name token, as the streaming cursor counts it.
        $cursor->kind();

        if ($valid) {
            return $cursor->consumeLexeme();
        }

        $token = $cursor->reread();
        $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected {$what}, got '{$token->lexeme}'", span: $token->span);

        return '';
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseFunctionDeclaration(TokenCursor $cursor, array $groups): Node
    {
        $tokenSpan      = $cursor->consumeHandle();
        $byRef      = $cursor->accept(TokenKind::Ampersand);
        $name       = $this->declaredName($cursor, TokenClass::isFunctionName($cursor->kind()), 'function name');

        if (isset(Deprecations::FUNCTION_NAMES[\strtolower($name)])) {
            $this->deprecations->noteFunctionName($name, $cursor);
        }

        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;

        $this->deprecations->noteReference($byRef, $returnType);

        $outer      = $this->deprecations->structor === null ? null : $this->deprecations->enterFunction(null);
        $function   = $this->writes->enterFunction($byRef);
        $body       = $this->parseBlockStatement($cursor);
        $yields     = $this->writes->leaveFunction($function, $cursor);

        if ($outer !== null) {
            $this->deprecations->leave($outer);
        }

        return WriteContext::generator(new FunctionNode($name, $params, $returnType, $body, $byRef, $groups, $cursor->join($tokenSpan, $body->extent())), $yields);
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseClassLike(TokenCursor $cursor, array $groups): Node
    {
        $start   = $cursor->currentHandle();
        $flags   = isset(self::CLASS_MODIFIERS[$cursor->kind()->name]) ? $this->parseClassModifiers($cursor) : 0;
        $keyword = $this->parseClassLikeKeyword($cursor);

        $kind = self::CLASS_KINDS[$keyword->name];
        $name = $this->parseClassLikeName($cursor, $kind);

        $lower = \strtolower($name);

        if (isset(Deprecations::CLASS_NAMES[$lower])) {
            $this->deprecations->noteClassName(kind: $kind, lower: $lower, cursor: $cursor);
        }

        // What PHP names the declaration in its messages: with its namespace.
        $class = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;

        switch ($keyword) {
            case TokenKind::KwInterface:
                $extends = $cursor->accept(TokenKind::KwExtends) ? $this->parseNameList($cursor, 'interface name') : [];
                $members = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new InterfaceNode($name, $extends, $members, $groups, $cursor->joinPrevious($start));

            case TokenKind::KwTrait:
                $members = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new TraitNode($name, $members, $groups, $cursor->joinPrevious($start));

            case TokenKind::KwEnum:
                $scalar     = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;
                $implements = $cursor->accept(TokenKind::KwImplements) ? $this->parseNameList($cursor, 'interface name') : [];
                $members    = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new EnumNode($name, $scalar, $implements, $members, $groups, $cursor->joinPrevious($start));

            default:
                $extends    = $cursor->accept(TokenKind::KwExtends) ? $this->parseClassReference($cursor, 'Cannot use "%s" as class name, as it is reserved') : null;
                $implements = $cursor->accept(TokenKind::KwImplements) ? $this->parseNameList($cursor, 'interface name') : [];
                $members    = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                $this->noteReadonlyClassDefault($flags, $members);

                return new ClassNode(
                    $name,
                    ($flags & self::CLASS_MODIFIERS['KwAbstract']) !== 0,
                    ($flags & self::CLASS_MODIFIERS['KwFinal']) !== 0,
                    ($flags & self::CLASS_MODIFIERS['KwReadonly']) !== 0,
                    $extends,
                    $implements,
                    $members,
                    $groups,
                    $cursor->joinPrevious($start),
                );
        }
    }

    /** @param list<Node> $members */
    private function noteReadonlyClassDefault(int $flags, array $members): void
    {
        if (($flags & self::CLASS_MODIFIERS['KwReadonly']) !== 0 && Php85CompatibilityRules::hasReadonlyClassDefault($members)) {
            $this->expr->notePhp86Syntax();
        }
    }

    /**
     * Consume the class-like keyword or preserve the class recovery default.
     * @return TokenKind::KwClass|TokenKind::KwInterface|TokenKind::KwTrait|TokenKind::KwEnum
     */
    private function parseClassLikeKeyword(TokenCursor $cursor): TokenKind
    {
        $keyword = $cursor->kind();

        if (\in_array(needle: $keyword, haystack: [TokenKind::KwClass, TokenKind::KwInterface, TokenKind::KwTrait, TokenKind::KwEnum], strict: true)) {
            $cursor->advance();

            return $keyword;
        }

        $found = $cursor->reread();
        $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected 'class', got '{$found->lexeme}'", span: $found->span);

        return TokenKind::KwClass;
    }

    /**
     * The name a class-like declares; empty when there is none. Zend lexes
     * the reserved class names but `static`, `array` and `callable` as
     * T_STRING and refuses them as it compiles the declaration
     * (zend_assert_valid_class_name()).
     */
    private function parseClassLikeName(TokenCursor $cursor, string $kind): string
    {
        $token = $cursor->kind();

        if ($token === TokenKind::Identifier || $token === TokenKind::KwEnum) {
            return $cursor->consumeLexeme();
        }

        if (!isset(self::RESERVED_CLASS_NAMES[$token->name])) {
            $cursor->expectKind(TokenKind::Identifier);

            return '';
        }

        $name = $cursor->rereadLexeme();
        $what = match ($kind) {
            'interface' => 'an interface name',
            'enum' => 'an enum name',
            default => "a {$kind} name",
        };
        $this->bag->error(code: DiagnosticCode::INVALID_CLASS_NAME, pass: PassKind::Parse, message: "Cannot use \"{$name}\" as {$what} as it is reserved", span: $cursor->consumeSpan());

        return $name;
    }

    /**
     * The body of a class-like declaration the deprecations entered:
     * $outer, what Deprecations::enterClass() returned, holds after it.
     *
     * @param array{string, string, ?string, bool} $outer
     * @return list<Node>
     */
    private function parseClassMembers(TokenCursor $cursor, array $outer): array
    {
        $members = $this->parseClassBody($cursor);
        $this->deprecations->leave($outer);

        return $members;
    }

    /**
     * @param string $kind what Zend calls the names, `interface name` or `trait name`
     *
     * @return list<Node>
     */
    private function parseNameList(TokenCursor $cursor, string $kind): array
    {
        $names = [];

        do {
            $names[] = $this->parseClassReference($cursor, "Cannot use \"%s\" as {$kind}, as it is reserved");
        } while ($cursor->accept(TokenKind::Comma));

        return $names;
    }

    // ── Class members ────────────────────────────────────────────────────

    /**
     * One member declaration, its comments on the first node it declares:
     * PHP binds a doc comment to the first property or constant of a list.
     *
     * @return list<Node>
     */
    private function parseClassMember(TokenCursor $cursor): array
    {
        $first  = $cursor->position;
        $groups = $this->parseAttributeGroups($cursor);
        $after  = $cursor->position;
        $nodes  = $this->parseMemberDeclaration($cursor, $groups);

        if ($nodes !== [] && (isset($this->comments->byToken[$first]) || isset($this->comments->byToken[$after]))) {
            $nodes[0] = $nodes[0]->withAttribute('comments', $this->commentsAround($first, $after));
        }

        return $nodes;
    }

    /**
     * The modifiers before a class, as the mask of their CLASS_MODIFIERS,
     * once the first one Zend refuses is reported (ModifierRules::classes()).
     */
    private function parseClassModifiers(TokenCursor $cursor): int
    {
        $flags  = 0;
        $tokens = [];
        $name   = $cursor->kind()->name;

        while (isset(self::CLASS_MODIFIERS[$name])) {
            $tokens[] = $cursor->consume();
            $flags   |= self::CLASS_MODIFIERS[$name];
            $name     = $cursor->kind()->name;
        }

        $this->reportModifier($tokens, ModifierRules::classes(\array_map(static fn(Token $token): TokenKind => $token->kind, $tokens)));

        return $flags;
    }

    /**
     * @param list<AttributeGroupNode> $groups
     * @return list<Node>
     */
    private function parseMemberDeclaration(TokenCursor $cursor, array $groups): array
    {
        $kind   = $cursor->kind();
        $start  = $cursor->rereadSpan();

        if ($kind === TokenKind::Semicolon) {
            // Unlike statement lists, class bodies have no empty statement.
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Unexpected ';' in class body", span: $start);
            $cursor->advance();

            return [];
        }

        if ($kind === TokenKind::KwUse) {
            return [$this->parseTraitUse($cursor)];
        }

        if ($kind === TokenKind::KwCase) {
            return [$this->parseEnumCase($cursor, $groups)];
        }

        $before    = $cursor->position;
        $modifiers = $this->parseModifiers($cursor);

        // A property needs at least one modifier (public, var, static, readonly…).
        if ($cursor->position === $before && !$cursor->check(TokenKind::KwConst) && !$cursor->check(TokenKind::KwFunction)) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected a modifier (public, protected, private, var, static or readonly), got '{$cursor->rereadLexeme()}'", span: $start);
        }

        $nodes = match (true) {
            $cursor->check(TokenKind::KwConst)    => $this->parseClassConstants($cursor, $modifiers, $groups, $start),
            $cursor->check(TokenKind::KwFunction) => [$this->parseMethod($cursor, $modifiers, $groups, $start)],
            default                               => $this->parseProperties($cursor, $modifiers, $groups, $start),
        };

        // No visibility keyword → implicitly public. Recorded as metadata so
        // printers can round-trip the source (`const X`, `function f()`).
        if ($modifiers['visibility'] === null) {
            $nodes = \array_map(static fn(Node $n): Node => $n->withAttribute('implicitVisibility', true), $nodes);
        }

        return $nodes;
    }

    /**
     * The modifiers before a member, or before a parameter for
     * PARAMETER_TARGET. A list Zend takes is a set built once
     * (ModifierRules::sets()), found by the list's key: the mask of its
     * modifiers, its target's code and its length, which tells a repeated
     * modifier. Any other list is checked and reported (checkedModifiers()).
     *
     * @return Modifiers
     */
    private function parseModifiers(TokenCursor $cursor, int $target = 0): array
    {
        $kinds = $cursor->kinds;
        $first = $cursor->position;
        $name  = (isset($kinds[$first]) ? $kinds[$first] : $this->streamedKind($cursor))->name;

        if (!isset(self::MODIFIERS[$name])) {
            return self::NO_MODIFIERS;
        }

        $mask = 0;

        do {
            $mask |= self::MODIFIERS[$name];
            $cursor->advance();
            $name = (isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $this->streamedKind($cursor))->name;
        } while (isset(self::MODIFIERS[$name]));

        // $name, the token after the list's, names a member's target.
        $target = $target === 0 ? (self::MODIFIER_TARGETS[$name] ?? 0) : $target;

        return $this->modifierSets[$mask | $target | (($cursor->position - $first) << self::MODIFIER_LENGTH_SHIFT)]
            ?? $this->checkedModifiers(cursor: $cursor, first: $first, target: ModifierRules::TARGETS[$target] ?? ModifierRules::PROPERTY);
    }

    /**
     * The current token's kind, read from a streamed cursor: the token is
     * kept, by position, for checkedModifiers(), which reads a list back
     * after the cursor has dropped it. A list starts a new record.
     */
    private function streamedKind(TokenCursor $cursor): TokenKind
    {
        if ($cursor->kinds !== null) {
            // Past a columnar stream's end.
            return $cursor->tokenKind();
        }

        $token    = $cursor->current();
        $position = $cursor->position;

        if (!isset($this->streamed[$position - 1])) {
            $this->streamed = [];
        }

        $this->streamed[$position] = $token;

        return $token->kind;
    }

    /**
     * The modifiers just read from $first, as the parse keeps them (a
     * modifier given again replaces the one before), once the first one
     * Zend refuses for $target is reported where Zend reports it: at the
     * modifier, or for `var` misplaced a syntax error at the token Zend
     * stops at.
     *
     * @return Modifiers
     */
    private function checkedModifiers(TokenCursor $cursor, int $first, string $target): array
    {
        $tokens = [];

        // A streamed cursor's list went through streamedKind(); a columnar one's tokens are its columns.
        for ($at = $first; $at < $cursor->position; ++$at) {
            $tokens[] = $cursor->kinds === null && isset($this->streamed[$at]) ? $this->streamed[$at] : $cursor->reread($at - $cursor->position);
        }

        $kinds = \array_map(static fn(Token $token): TokenKind => $token->kind, $tokens);
        $error = ModifierRules::member(kinds: $kinds, target: $target);

        if ($error !== null && $error[1] === null) {
            $token = $tokens[$error[0]] ?? $cursor->reread();
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected variable, got '{$token->lexeme}'", span: $token->span);
        } elseif ($error !== null) {
            $this->bag->error(code: DiagnosticCode::INVALID_MODIFIER, pass: PassKind::Parse, message: $error[1], span: $tokens[$error[0]]->span);
        }

        return ModifierRules::applied($kinds);
    }

    /**
     * Reports $error, a class's or an anonymous class's (ModifierRules), at
     * the modifier of $modifiers it names.
     *
     * @param list<Token>               $modifiers
     * @param array{int, string}|null $error
     */
    private function reportModifier(array $modifiers, ?array $error): void
    {
        if ($error !== null) {
            $this->bag->error(code: DiagnosticCode::INVALID_MODIFIER, pass: PassKind::Parse, message: $error[1], span: $modifiers[$error[0]]->span);
        }
    }

    /**
     * @param Modifiers                $m
     * @param list<AttributeGroupNode> $groups
     */
    private function parseMethod(TokenCursor $cursor, array $m, array $groups, Span $start): Node
    {
        $cursor->advance(); // function
        $byRef      = $cursor->accept(TokenKind::Ampersand);
        $name       = $this->declaredName($cursor, ($cursor->kinds[$cursor->position] ?? null) === TokenKind::Identifier || TokenClass::isLabel($cursor->lexeme()), 'method name'); // semi-reserved words allowed (PHP ≥ 7.0)
        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;
        $body       = null;

        $this->deprecations->noteReference($byRef, $returnType);

        $lower      = \strtolower($name);
        $yields     = false;

        if ($cursor->check(TokenKind::LeftBrace)) {
            // A constructor's or destructor's body is entered for its returns and yields.
            $structor = Deprecations::STRUCTORS[$lower] ?? null;
            $outer    = $structor === null ? null : $this->deprecations->enterFunction($structor);
            $function = $this->writes->enterFunction($byRef);
            $body     = $this->parseBlockStatement($cursor);
            $yields   = $this->writes->leaveFunction($function, $cursor);

            if ($outer !== null) {
                $this->deprecations->leave($outer);
            }
        } else {
            $this->endStatement($cursor); // abstract or interface method
        }

        $method = WriteContext::generator(new MethodNode(
            $name,
            $m['visibility'] ?? Visibility::Public,
            $m['static'],
            $m['abstract'],
            $m['final'],
            $byRef,
            $params,
            $returnType,
            $body,
            $groups,
            $cursor->joinPrevious($start),
        ), $yields);

        if ($lower === '__debuginfo') {
            $this->deprecations->noteDebugInfo($method);
        }

        return $method;
    }

    /**
     * @param Modifiers                $m
     * @param list<AttributeGroupNode> $groups
     *
     * @return list<Node>
     */
    private function parseClassConstants(TokenCursor $cursor, array $m, array $groups, Span $start): array
    {
        $cursor->advance(); // const

        // PHP 8.3 typed constants: a type precedes the name
        $type  = $cursor->peekKind(1) !== TokenKind::Assign ? $this->parseTypeDeclaration($cursor) : null;
        $nodes = [];

        do {
            // Semi-reserved words are valid constant names; Zend refuses `class` as it declares it (LocalDeclarationRules).
            $cursor->kind();
            $name = $this->declaredName($cursor, TokenClass::isLabel($cursor->rereadLexeme()), 'constant name');
            $cursor->expectKind(TokenKind::Assign);
            $value    = $this->expr->parse($cursor);
            $constant = new ClassConstantNode(
                $m['visibility'] ?? Visibility::Public,
                $name,
                $value,
                $type,
                $m['final'],
                Span::merge($start, $value->extent()),
                $groups,
            );
            $nodes[] = $constant;

            if (\strtolower($name) === 'namespace') {
                $this->deprecations->noteNamespaceConstant($constant);
            }
        } while ($cursor->accept(TokenKind::Comma));

        $this->endStatement($cursor);

        return $nodes;
    }

    /**
     * SPEC-002 PropertyDeclaration: [type] $name [= default] (";" | hooks)
     *
     * @param Modifiers                $m
     * @param list<AttributeGroupNode> $groups
     *
     * @return list<Node>
     */
    private function parseProperties(TokenCursor $cursor, array $m, array $groups, Span $start): array
    {
        $type  = $cursor->check(TokenKind::Variable) ? null : $this->parsePropertyType($cursor);
        $nodes = [];

        do {
            $before = $cursor->position;
            $cursor->expectKind(TokenKind::Variable);

            if ($cursor->position === $before) {
                return $nodes;
            }

            $var = $cursor->previousLexeme();

            $default = $cursor->accept(TokenKind::Assign) ? $this->expr->parse($cursor) : null;
            if ($m['readonly'] && $default !== null) {
                $this->expr->notePhp86Syntax();
            }
            $nodes[] = new PropertyNode(
                $m['visibility'] ?? Visibility::Public,
                $m['write'],
                $m['readonly'],
                $m['static'],
                $type,
                \substr($var, 1),
                $default,
                [],
                $groups,
                $cursor->joinPrevious($start),
                $m['abstract'],
                $m['final'],
            );

            if ($cursor->check(TokenKind::LeftBrace)) {
                return $this->hookedProperties(cursor: $cursor, nodes: $nodes, start: $start); // a hooked property ends at its closing brace
            }
        } while ($cursor->accept(TokenKind::Comma));

        $this->endStatement($cursor);

        return $nodes;
    }

    /** A property's type: `static` types a return value only (Zend: type_expr_without_static). */
    private function parsePropertyType(TokenCursor $cursor): Node
    {
        $type = $this->parseTypeDeclaration($cursor);

        if (\preg_match('/(?:^|[?|&(])static(?:$|[|&)])/i', self::typeText($type)) === 1) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Unexpected 'static' in a property type", span: $type->span());
        }

        return $type;
    }

    /**
     * $nodes, the properties of a declaration so far, the last one with the
     * hook list at the cursor (hooked_property). A hook list is rare: the
     * common path builds each property once, without hooks, and this builds
     * the last one again with them. Zend's grammar takes a hook list only
     * on a declaration of one property: after another, it expects `,` or
     * `;` there.
     *
     * @param non-empty-list<PropertyNode> $nodes
     * @return list<PropertyNode>
     */
    private function hookedProperties(TokenCursor $cursor, array $nodes, Span $start): array
    {
        $plain = \array_pop($nodes);

        if ($nodes !== []) {
            $this->bag->error(code: DiagnosticCode::MISSING_SEMICOLON, pass: PassKind::Parse, message: "Expected Comma|Semicolon, got '{'", span: $cursor->currentSpan());
        }

        [$hooks, $empty] = $this->parsePropertyHooks($cursor);
        $nodes[] = $this->withHookList(new PropertyNode(
            $plain->visibility(),
            $plain->writeVisibility(),
            $plain->isReadonly(),
            $plain->isStatic(),
            $plain->type(),
            $plain->name(),
            $plain->default_(),
            $hooks,
            $plain->attributeGroups(),
            $cursor->joinPrevious($start),
            $plain->isAbstract(),
            $plain->isFinal(),
        ), $empty);

        return $nodes;
    }

    /**
     * $param, the parameter just parsed, built again with the hook list at
     * the cursor, which makes it a promoted property (zend_compile_params()).
     * Like hookedProperties(), off the common path.
     */
    private function hookedParameter(TokenCursor $cursor, ParamNode $param, Span|int $start): ParamNode
    {
        [$hooks, $empty] = $this->parsePropertyHooks($cursor);

        return $this->withHookList(new ParamNode(
            $param->type(),
            $param->name(),
            $param->default_(),
            $param->isVariadic(),
            $param->isByRef(),
            $param->visibility(),
            $param->isReadonly(),
            $hooks,
            $cursor->joinPrevious($start),
            $param->writeVisibility(),
            $param->attributeGroups(),
            $param->isFinal(),
        ), $empty);
    }

    /**
     * $member, built with its hook list: an empty one noted on it, the
     * error PhpTypeChecker reports in Zend's order, and the hook names and
     * the empty list noted for a parser without it (noteHooks()).
     *
     * @template T of PropertyNode|ParamNode
     * @param T $member
     * @return T
     */
    private function withHookList(PropertyNode|ParamNode $member, bool $empty): PropertyNode|ParamNode
    {
        $this->noteHooks(property: $member, empty: $empty);

        return $empty ? $member->withAttribute('emptyHookList', true) : $member;
    }

    /**
     * A hook list (property_hook_list): the hooks, and whether the list is
     * empty, which Zend's grammar accepts and its compiler rejects.
     *
     * @return array{list<PropertyHookNode>, bool}
     */
    private function parsePropertyHooks(TokenCursor $cursor): array
    {
        $cursor->advance(); // {
        $hooks = [];
        $empty = $cursor->check(TokenKind::RightBrace);

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $before = $cursor->position;
            $hook   = $this->parsePropertyHook($cursor);

            if ($hook !== null) {
                $hooks[] = $hook;
            }

            if ($cursor->position === $before) {
                $this->skipUnexpected($cursor);
            }
        }

        $cursor->expectKind(TokenKind::RightBrace);

        return [$hooks, $empty];
    }

    /**
     * SPEC-002 PropertyHook: [attrs] [modifiers] [&] name [(params)] body.
     * Zend's grammar takes any identifier as the name and any parameter
     * list; its compiler rejects the names other than get and set and the
     * lists a hook may not have (PhpTypeChecker). A name not spelt `get` or
     * `set` is kept as the attribute `name`, the hook then being a get
     * hook; a list of other than one parameter keeps its length as
     * `parameterCount`, the hook its first parameter.
     */
    private function parsePropertyHook(TokenCursor $cursor): ?PropertyHookNode
    {
        $first   = $cursor->position;
        $groups  = $this->parseAttributeGroups($cursor);
        $after   = $cursor->position;
        $start   = $cursor->currentHandle();
        $isFinal = $this->parseHookModifiers($cursor);
        $byRef   = $cursor->accept(TokenKind::Ampersand);
        $name    = $cursor->lexeme();

        // get and set lex as identifiers, like any name Zend's grammar takes here (T_STRING).
        if (!$cursor->check(TokenKind::Identifier)) {
            $cursor->expectKind(TokenKind::KwGet);

            return null;
        }

        $cursor->advance();
        $kind   = \strtolower($name) === 'set' ? PropertyHookKind::Set : ($byRef ? PropertyHookKind::GetByRef : PropertyHookKind::Get);
        $params = $cursor->check(TokenKind::LeftParen) ? $this->parseParameterList($cursor) : null;
        $param  = $params[0] ?? null;

        $isShort = false;
        $body    = null;
        // A hook's body is a function of its own, returning by reference as `&get`.
        $function = $this->writes->enterFunction($kind === PropertyHookKind::GetByRef);

        if ($cursor->accept(TokenKind::DoubleArrow)) {
            $isShort = true;
            $body    = $this->expr->parse($cursor);

            // A short get hook returns its body: by reference, it writes the variable.
            if ($kind === PropertyHookKind::GetByRef) {
                $this->writes->returnedByReference($body);
            }
            $this->endStatement($cursor);
        } elseif ($cursor->check(TokenKind::LeftBrace)) {
            $body = $this->parseBlockStatement($cursor);
        } else {
            $this->endStatement($cursor); // abstract hook: `get;`
        }

        $yields = $this->writes->leaveFunction($function, $cursor);

        // Recovery may retain an unconsumed token as an ErrorNode. Include
        // structural children, not just the range of consumed tokens.
        $span = self::spanIncludingChildren($cursor->joinPrevious($start), [...$groups, $param, $body]);

        $this->deprecations->noteHookReference(kind: $kind, byRef: $byRef, span: $span);
        $hook = self::withComments(WriteContext::generator(new PropertyHookNode($kind, $isFinal, $body === null, $isShort, $param, $body, $span), $yields), $this->commentsAround($first, $after));
        $hook = self::withHookHead(hook: $hook, name: $name, params: $params);

        return $groups === [] ? $hook : $hook->withAttribute('attributeGroups', $groups);
    }

    /**
     * $hook with what its fields leave out of its head as written, errors
     * Zend's compiler reports (PropertyDeclarationRules): its name when it
     * is not `get` or `set` exactly, and the number of its parameters when
     * it has a list of other than one.
     *
     * @param list<ParamNode>|null $params
     */
    private static function withHookHead(PropertyHookNode $hook, string $name, ?array $params): PropertyHookNode
    {
        if ($name !== 'get' && $name !== 'set') {
            $hook = $hook->withAttribute('name', $name);
        }

        if ($params !== null && \count($params) !== 1) {
            $hook = $hook->withAttribute('parameterCount', \count($params));
        }

        return $hook;
    }

    /** The modifier $kind spells before a hook (HOOK_MODIFIERS), or null. */
    private static function hookModifier(TokenKind $kind): ?string
    {
        return self::HOOK_MODIFIERS[$kind->name] ?? null;
    }

    /**
     * A hook's modifiers (property_hook_modifiers): Zend accepts only
     * `final`, once, and raises its compile error at the first other one
     * or at a second `final` as it parses (zend_modifier_list_to_flags());
     * whether the hook is final.
     */
    private function parseHookModifiers(TokenCursor $cursor): bool
    {
        $final = false;
        $error = null;

        while (($word = self::hookModifier($cursor->kind())) !== null) {
            $error ??= match (true) {
                $word !== 'final' => ["Cannot use the {$word} modifier on a property hook", $cursor->currentSpan()],
                $final            => ['Multiple final modifiers are not allowed', $cursor->currentSpan()],
                default           => null,
            };
            $final = $final || $word === 'final';
            $cursor->advance();
        }

        if ($error !== null) {
            $this->bag->error(code: DiagnosticCode::INVALID_HOOK_MODIFIER, pass: PassKind::Parse, message: $error[0], span: $error[1]);
        }

        return $final;
    }

    /** @param list<Node|null> $children */
    private static function spanIncludingChildren(Span $span, array $children): Span
    {
        foreach ($children as $child) {
            if ($child !== null) {
                $span = Span::merge($span, $child->span());
            }
        }

        return $span;
    }

    private function parseParameter(TokenCursor $cursor): ParamNode
    {
        // The comments PHP 8.6 reads the parameter's doc comment from
        // (ADR-015): before each attribute group, before each of its parts
        // past the groups up to the first token of its default value or
        // else the token after its variable, and before the token after the
        // default value. Those inside attribute arguments, the default value
        // and the hooks stay unattached, as inside any expression or member.
        $comments = [];
        $groups   = [];

        while ($cursor->check(TokenKind::AttributeStart)) {
            array_push($comments, ...$this->comments->take($cursor->position));
            $groups[] = $this->parseAttributeGroup($cursor);
        }

        $after  = $cursor->position;
        $start  = $cursor->currentHandle();
        $m      = $this->parseModifiers($cursor, self::PARAMETER_TARGET); // constructor promotion
        $type   = isset(self::UNTYPED_PARAMETER[$cursor->kind()->name]) ? null : $this->parseTypeDeclaration($cursor);

        $byRef    = $cursor->accept(TokenKind::Ampersand);
        $variadic = $cursor->accept(TokenKind::Ellipsis);
        $before   = $cursor->position;
        $cursor->expectKind(TokenKind::Variable);
        $name     = $cursor->position === $before ? '' : \substr($cursor->previousLexeme(), 1);
        $assign   = $cursor->accept(TokenKind::Assign);
        $last     = $cursor->position; // the default value's first token, else the separator or the hook list
        $default  = $assign ? $this->expr->parse($cursor) : null;
        $end      = $cursor->position;

        $param = new ParamNode(
            $type,
            $name,
            $default,
            $variadic,
            $byRef,
            $m['visibility'],
            $m['readonly'],
            [],
            $cursor->joinPrevious($start),
            $m['write'],
            $groups,
            $m['final'],
        );

        if ($cursor->check(TokenKind::LeftBrace)) {
            $param = $this->hookedParameter(cursor: $cursor, param: $param, start: $start);
        }

        if ($this->comments->byToken !== []) {
            $comments = $this->appendParameterComments($comments, $after, $last, $end);
        }

        return $comments === [] ? $param : $param->withAttribute('comments', $comments);
    }

    /**
     * @param list<array{int, string, int, int}> $comments
     * @return list<array{int, string, int, int}>
     */
    private function appendParameterComments(array $comments, int $after, int $last, int $end): array
    {
        $buffer = $this->comments;

        for ($at = $after; $at <= $last; ++$at) {
            if (isset($buffer->byToken[$at])) {
                array_push($comments, ...$buffer->take($at));
            }
        }

        if (isset($buffer->byToken[$end])) {
            $comments = [...$comments, ...$buffer->take($end)];
        }

        return $comments;
    }

    private function parseTraitUse(TokenCursor $cursor): Node
    {
        $tokenSpan       = $cursor->consumeHandle();
        $traits      = $this->parseNameList($cursor, 'trait name');
        $adaptations = [];

        if ($cursor->accept(TokenKind::LeftBrace)) {
            while (!$cursor->isAtEnd() && !$cursor->check(TokenKind::RightBrace)) {
                $before        = $cursor->position;
                $adaptations[] = $this->parseTraitAdaptation($cursor);

                if ($cursor->position === $before) {
                    $cursor->advance();
                }
            }

            $cursor->expectKind(TokenKind::RightBrace);
        } else {
            $this->endStatement($cursor);
        }

        return new TraitUseNode($traits, $adaptations, $cursor->joinPrevious($tokenSpan));
    }

    /** `T::m insteadof U, V;` or `[T::]m as [visibility|final] [alias];` */
    private function parseTraitAdaptation(TokenCursor $cursor): Node
    {
        $start = $cursor->currentHandle();
        $trait = null;

        if ($cursor->peekKind(1) === TokenKind::DoubleColon) {
            $trait = $this->parseClassReference($cursor, 'Cannot use "%s" as trait name, as it is reserved');
            $cursor->advance();
        }

        $method = $this->declaredName($cursor, TokenClass::isLabel($cursor->lexeme()), 'method name');

        if ($trait !== null && $cursor->accept(TokenKind::KwInsteadof)) {
            $insteadof = $this->parseNameList($cursor, 'trait name');
            $this->endStatement($cursor);

            return new TraitPrecedenceNode($trait, $method, $insteadof, $cursor->joinPrevious($start));
        }

        $cursor->expectKind(TokenKind::KwAs);
        $visibility = self::visibilityOf($cursor->kind());

        if ($visibility !== null) {
            $cursor->advance();
        }

        $final    = $visibility === null && $cursor->accept(TokenKind::KwFinal);
        $modifier = $visibility === null && !$final ? $this->aliasModifier($cursor) : null;
        $alias    = $cursor->check(TokenKind::Semicolon) ? null : $this->declaredName($cursor, TokenClass::isLabel($cursor->lexeme()), 'alias');
        $this->endStatement($cursor);

        return new TraitAliasNode(
            $trait,
            $method,
            $visibility,
            $final,
            $alias,
            $cursor->joinPrevious($start),
            $modifier,
        );
    }

    /**
     * A member modifier after `as` that is neither a visibility nor final:
     * Zend's grammar takes it (member_modifier), then refuses `readonly`
     * and a set visibility on a method as it parses it
     * (zend_modifier_token_to_flag()), `static` and `abstract` as it
     * compiles the alias.
     */
    private function aliasModifier(TokenCursor $cursor): ?string
    {
        $kind = $cursor->kind();

        if (!isset(self::ALIAS_MODIFIERS[$kind->name])) {
            return null;
        }

        $message = ModifierRules::onMethod($kind);

        if ($message !== null) {
            $this->bag->error(code: DiagnosticCode::INVALID_MODIFIER, pass: PassKind::Parse, message: $message, span: $cursor->currentSpan());
        }

        $modifier = strtolower($cursor->lexeme());
        $cursor->advance();

        return $modifier;
    }

    private static function visibilityOf(TokenKind $kind): ?Visibility
    {
        return match ($kind->name) {
            'KwPublic'    => Visibility::Public,
            'KwProtected' => Visibility::Protected,
            'KwPrivate'   => Visibility::Private,
            default                => null,
        };
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseEnumCase(TokenCursor $cursor, array $groups): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $name  = $cursor->consumeLexeme();
        $value = $cursor->accept(TokenKind::Assign) ? $this->expr->parse($cursor) : null;
        $this->endStatement($cursor);

        $case = new EnumCaseNode($name, $value, $groups, $cursor->joinPrevious($tokenSpan));

        if (\strtolower($name) === 'namespace') {
            $this->deprecations->noteNamespaceConstant($case);
        }

        return $case;
    }

    // ── Types ────────────────────────────────────────────────────────────

    private function parseIntersectionType(TokenCursor $cursor): Node
    {
        $start = $cursor->currentHandle();
        $parts = [$this->parseTypeAtom($cursor)];
        $kinds = $cursor->kinds;

        // `A&B $x` is an intersection; `A &$x` is a by-reference parameter
        while ((isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind())->name === 'Ampersand') {
            $nextName = $cursor->peekKind(1)->name;

            if ($nextName === 'Variable' || $nextName === 'Ellipsis') {
                break;
            }

            $cursor->advance();
            $parts[] = $this->parseTypeAtom($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = \implode('&', \array_map(self::typeText(...), $parts));

        return new TypeNode($text, false, false, true, $parts, $cursor->join($start, $parts[\count($parts) - 1]->extent()));
    }

    private function parseTypeAtom(TokenCursor $cursor): Node
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        if ($budget !== null) {
            $budget->enter($cursor->previousSpan());
        }
        ++$this->depth;

        $node = $this->parseTypeAtomAt($cursor);
        if ($budget !== null) {
            $budget->observe($node);
        }
        --$this->depth;
        if ($budget !== null) {
            $budget->leave();
        }

        return $node;
    }

    private function parseTypeAtomAt(TokenCursor $cursor): Node
    {
        $kinds = $cursor->kinds;
        $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

        if ($kind->name === 'LeftParen') {
            // DNF group (PHP 8.2): (A&B)|null
            $cursor->advance();
            $open  = $cursor->previousHandle();
            $inner = $this->parseIntersectionType($cursor);

            return $inner->withAttribute('parenthesized', true)->withAttribute('parenthesizedSpan', $cursor->joinExpect($open, TokenKind::RightParen));
        }

        if (TokenClass::isType($kind)) {
            $type = new TypeNode($cursor->rereadLexeme(), false, false, false, [], $cursor->consumeSpan());
            $this->deprecations->noteTypeName($type, $this->namespace);

            return $type;
        }

        $cursor->expectKind(TokenKind::Identifier);
        $token = $cursor->reread();

        return new ErrorNode($token->span, "Expected type, got '{$token->lexeme}'", DiagnosticCode::UNEXPECTED_TOKEN, []);
    }

    private static function typeText(Node $type): string
    {
        if (!$type instanceof TypeNode) {
            return '?';
        }

        // A part is never nullable: `?` applies to a whole declaration.
        $text = $type->name();

        return $type->attribute('parenthesized') === true ? "({$text})" : $text;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function parseDiscardableExpression(TokenCursor $cursor): Node
    {
        $cast = $cursor->accept(TokenKind::CastVoid) ? $cursor->previousSpan() : null;
        $operand = $this->expr->parse($cursor);

        if ($cast === null) {
            return $operand;
        }

        $node = new CastNode(TokenKind::CastVoid, $operand, Span::merge($cast, $operand->extent()));
        $cursor->budget?->observe($node);

        return $node;
    }

    /** @return list<Node> */
    private function parseExpressionList(TokenCursor $cursor, TokenKind $end, bool $allowVoid = false): array
    {
        $items = [];

        while (!$cursor->check($end) && !$cursor->isAtEnd()) {
            $items[] = $allowVoid ? $this->parseDiscardableExpression($cursor) : $this->expr->parse($cursor);

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        return $items;
    }

    // ── Comments ─────────────────────────────────────────────────────────

    /**
     * The comments before the token at $first, where a construct starts,
     * then those before the token at $after, past its attribute groups: the
     * same index when it has none (ADR-015). Callers ask after parsing the
     * construct, which no construct inside it starts at either token.
     *
     * @return list<array{int, string, int, int}>
     */
    private function commentsAround(int $first, int $after): array
    {
        return $first === $after ? $this->comments->take($first) : [...$this->comments->take($first), ...$this->comments->take($after)];
    }

    /**
     * $node holding $comments; the node itself when there are none, so a
     * source without comments builds the tree it built before ADR-015.
     *
     * @template T of Node
     * @param T                                   $node
     * @param list<array{int, string, int, int}> $comments entries, as CommentBuffer::take() gives them
     * @return T
     */
    private static function withComments(Node $node, array $comments): Node
    {
        return $comments === [] ? $node : $node->withAttribute('comments', $comments);
    }

    private function atStatementEnd(TokenCursor $cursor): bool
    {
        $kind = ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind());

        return $kind === TokenKind::Semicolon || $kind === TokenKind::CloseTag || $kind === TokenKind::Eof;
    }

    private function skipTag(TokenCursor $cursor): null
    {
        $cursor->advance();

        return null;
    }

    /** $node, a statement of the list being parsed, marked when it comes just after an empty statement of the file's top-level list. */
    private function afterEmptyStatement(Node $node): Node
    {
        if ($this->depth !== 0) {
            return $node;
        }

        $this->emptyStatement = false;

        return $node->withAttribute('afterEmptyStatement', true);
    }

    /** A closing tag where a statement starts: Zend's parser reads it as `;`, an empty statement. */
    private function skipCloseTag(TokenCursor $cursor): null
    {
        $this->emptyStatement = $this->emptyStatement || $this->depth === 1;

        return $this->skipTag($cursor);
    }

    private function skipUnexpected(TokenCursor $cursor): null
    {
        $token = $cursor->consume();
        $this->bag->error(
            code: DiagnosticCode::UNEXPECTED_DELIMITER,
            pass: PassKind::Parse,
            message: "Unexpected '{$token->lexeme}'",
            span: $token->span,
        );
        $this->bag->suppressCascade(10, DiagnosticCode::UNEXPECTED_DELIMITER);

        return null;
    }

    /** Milliseconds since $start, a reading of hrtime(true). */
    private static function elapsedMs(int|float $start): float
    {
        return ((float) \hrtime(true) - (float) $start) / 1e6;
    }
}
