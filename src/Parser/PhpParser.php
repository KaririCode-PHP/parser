<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Decl\AttributeGroupNode;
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
use KaririCode\Parser\AST\Decl\TraitAliasNode;
use KaririCode\Parser\AST\Decl\TraitPrecedenceNode;
use KaririCode\Parser\AST\Decl\TraitUseNode;
use KaririCode\Parser\AST\Decl\TypeNode;
use KaririCode\Parser\AST\Decl\UseNode;
use KaririCode\Parser\AST\ErrorNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Expr\CastNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Expr\AssignNode;
use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\AST\Stmt\StaticVariableNode;
use KaririCode\Parser\Optimization\AstCache;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\BreakNode;
use KaririCode\Parser\AST\Stmt\CatchNode;
use KaririCode\Parser\AST\Stmt\ConstNode;
use KaririCode\Parser\AST\Stmt\ContinueNode;
use KaririCode\Parser\AST\Stmt\DeclareNode;
use KaririCode\Parser\AST\Stmt\DoWhileNode;
use KaririCode\Parser\AST\Stmt\EchoNode;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\FinallyNode;
use KaririCode\Parser\AST\Stmt\ForEachNode;
use KaririCode\Parser\AST\Stmt\ForStmtNode;
use KaririCode\Parser\AST\Stmt\GlobalNode;
use KaririCode\Parser\AST\Stmt\GotoNode;
use KaririCode\Parser\AST\Stmt\IfNode;
use KaririCode\Parser\AST\Stmt\HaltCompilerNode;
use KaririCode\Parser\AST\Stmt\InlineHtmlNode;
use KaririCode\Parser\AST\Stmt\LabelNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\AST\Stmt\ReturnNode;
use KaririCode\Parser\AST\Stmt\StaticVarNode;
use KaririCode\Parser\AST\Stmt\SwitchCaseNode;
use KaririCode\Parser\AST\Stmt\SwitchNode;
use KaririCode\Parser\AST\Stmt\ThrowNode;
use KaririCode\Parser\AST\Stmt\TryCatchNode;
use KaririCode\Parser\AST\Stmt\UnsetNode;
use KaririCode\Parser\AST\Stmt\UseGroupNode;
use KaririCode\Parser\AST\Stmt\WhileNode;
use KaririCode\Parser\Contract\Binder;
use KaririCode\Parser\Contract\BudgetAwareBinder;
use KaririCode\Parser\Contract\BudgetAwareTypeChecker;
use KaririCode\Parser\Contract\Parser;
use KaririCode\Parser\Contract\TypeChecker;
use KaririCode\Parser\Contract\VersionAwareTypeChecker;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Lexer\CommentBuffer;
use KaririCode\Parser\Lexer\NativeTokenStream;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\Pratt\ExpressionParser;
use KaririCode\Parser\Parser\Pratt\TokenClass;
use KaririCode\Parser\Parser\Recovery\ErrorRecovery;
use KaririCode\Parser\Semantic\SymbolTable;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\SemanticContext;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/**
 * Runs the pipeline on one source — lex, parse, then bind and type-check
 * when a Binder and a TypeChecker are injected — and returns the tree with
 * every diagnostic; syntax errors become ErrorNodes and diagnostics, never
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
 *     $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
 *     $result = $parser->parse($source);
 *     $errors = $result->diagnostics->errors();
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

    /** Modifier kinds, by name. */
    private const array MODIFIERS = [
        'KwPublic' => true, 'KwProtected' => true, 'KwPrivate' => true, 'KwPublicSet' => true,
        'KwProtectedSet' => true, 'KwPrivateSet' => true, 'KwStatic' => true, 'KwAbstract' => true,
        'KwFinal' => true, 'KwReadonly' => true, 'KwVar' => true,
    ];
    private const int MAX_INDEXED_TOKENS = 16384;

    /** What PHP's messages call each class-like declaration, by keyword. */
    private const array CLASS_KINDS = ['KwClass' => 'class', 'KwInterface' => 'interface', 'KwTrait' => 'trait', 'KwEnum' => 'enum'];

    /** Kinds that start a parameter with no type: its variable, `&` or `...`. */
    private const array UNTYPED_PARAMETER = ['Variable' => true, 'Ampersand' => true, 'Ellipsis' => true];

    private float $lexMs = 0.0;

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
            [$ast, $timings] = $this->parseSyntax(source: $source, optimize: $config->optimize && $budget === null, budget: $budget);
            $budget?->observe($ast);

            if ($config->targetVersion === PhpVersion::Php84) {
                $this->bag->clearCascade();
                Php84CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);
            }

            if ($config->targetVersion === PhpVersion::Php86) {
                $this->reportPhp86Rejects($ast);
            } else {
                $this->bag->clearCascade();

                Php85CompatibilityRules::checkWrites(root: $ast, bag: $this->bag);

                // A parse that built none of the nodes the rules report has
                // nothing to report; skip walking the whole tree. Budgeted
                // parses keep the walk for its checkpoints.
                if ($budget !== null || $this->php86Syntax) {
                    Php85CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);
                }
            }

            if ($ast->attribute('deprecations') !== null) {
                Deprecations::report(tree: $ast, target: $config->targetVersion, bag: $this->bag);
            }
            $timings = $this->runSemantic(ast: $ast, config: $config, timings: $timings, budget: $budget);
            $budget?->checkpoint($ast->span());

            return new ParseResult(ast: $ast, diagnostics: $this->bag, passTimings: $timings);
        } catch (ResourceExhausted) {
            return new ParseResult(ast: null, diagnostics: $this->bag);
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
            $this->topDepth  = 1;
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

            $ast = self::withNotes(ast: $ast, notes: $notes, source: $source);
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

    /** The errors only PHP 8.6 reports, which its parse noted on $ast (WriteContext). */
    private function reportPhp86Rejects(Node $ast): void
    {
        /** @var list<array{string, Span}> $rejects */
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
     * @param array{list<array{string, Span}>, list<array{PhpVersion, string, Span}>, list<array{string, Span}>} $notes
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
        $columns = $this->native->columns(source: $source, comments: $this->comments = new CommentBuffer());

        if ($columns !== null) {
            $this->lexMs = self::elapsedMs($start);

            return \count($columns[0]) <= self::MAX_INDEXED_TOKENS ? TokenCursor::fromColumns(columns: $columns, bag: $this->bag) : null;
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
            if (\count($tokens) === self::MAX_INDEXED_TOKENS) {
                return null;
            }

            if ($this->comments->pending !== []) {
                $this->comments->attachPending(\count($tokens));
            }

            $tokens[] = $token;
        }

        return $probe->isEmpty() ? $tokens : null;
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
                $this->bag->clearCascade();
                $t0 = \hrtime(true);
                $this->checkTypes(ast: $ast, symbols: $symbols, budget: $budget, targetVersion: $config->targetVersion);
                $timings[PassKind::TypeCheck->name] = self::elapsedMs($t0);
            }
        }

        return $timings;
    }

    private function checkTypes(Node $ast, SymbolTable $symbols, ?ResourceBudget $budget, PhpVersion $targetVersion): void
    {
        if ($this->typeChecker instanceof VersionAwareTypeChecker) {
            $this->typeChecker->checkForVersion(ast: $ast, symbols: $symbols, bag: $this->bag, context: new SemanticContext(targetVersion: $targetVersion, budget: $budget));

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
            return new ErrorNode(nodeSpan: $cursor->spanOf($open), message: "Expected '{'", code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::LeftBrace]);
        }

        $statements = $this->parseStatementsUntil($cursor, [TokenKind::RightBrace]);
        $close      = $cursor->expectHandle(TokenKind::RightBrace);

        return new BlockNode($statements, $cursor->join($open, $close));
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

        while (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::RightParen && ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::Eof) {
            $before   = $cursor->position;
            $param    = $this->parseParameter($cursor);
            $params[] = $param;

            if ($param->default_() !== null) {
                $defaults[] = $param;
            }

            if (!(($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Comma && $cursor->step()) || $cursor->position === $before) {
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

        if ($kinds !== null && $this->depth < ErrorRecovery::MAX_DEPTH) {
            $position = $cursor->position;
            $next     = $kinds[$position + 1] ?? TokenKind::Eof;

            if ($next !== TokenKind::Pipe && $next !== TokenKind::Ampersand && TokenClass::isType($kinds[$position] ?? TokenKind::Eof)) {
                $type = new TypeNode(name: $cursor->lexemes[$position], isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $cursor->consumeSpan());
                $this->deprecations->noteTypeName(type: $type, namespace: $this->namespace);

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

            return new TypeNode(name: self::typeText($inner), isNullable: true, isUnion: false, isIntersection: false, parts: [], nodeSpan: $cursor->join($start, $inner->extent()));
        }

        $parts = [$this->parseIntersectionType($cursor)];

        while ($cursor->accept(TokenKind::Pipe)) {
            $parts[] = $this->parseIntersectionType($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = \implode('|', \array_map(self::typeText(...), $parts));

        return new TypeNode(name: $text, isNullable: false, isUnion: true, isIntersection: false, parts: $parts, nodeSpan: $cursor->join($start, $parts[\count($parts) - 1]->extent()));
    }

    /** @internal StatementContext, for the Pratt engine. */
    #[\Override]
    public function parseAttributeGroups(TokenCursor $cursor): array
    {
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
                $args = $this->expr->parseArgumentList($cursor);
                $end  = $cursor->expectSpan(TokenKind::RightParen);
            }

            $attrs[] = new AttributeNode(name: $name instanceof NameNode ? $name->name() : '', arguments: $args, nodeSpan: Span::merge($name->extent(), $end));

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        $close = $cursor->expectHandle(TokenKind::RightBracket);

        return new AttributeGroupNode($attrs, $cursor->join($openSpan, $close));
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

        while (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::RightBrace && ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::Eof) {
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

    /** @return list<Node> */
    /**
     * @param list<TokenKind> $terminators
     * @return list<Node>
     */
    private function parseStatementsUntil(TokenCursor $cursor, array $terminators = []): array
    {
        $statements = [];

        // Kind reads straight from a columnar cursor; tokenKind() otherwise.
        while (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::Eof && !\in_array(needle: $cursor->kinds[$cursor->position] ?? $cursor->tokenKind(), haystack: $terminators, strict: true)) {
            $statement = $this->parseStatement($cursor);

            if ($statement !== null) {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    private function parseStatement(TokenCursor $cursor): ?Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        $budget?->enter($cursor->previousSpan());
        ++$this->depth;

        try {
            $before = $cursor->position;
            $node   = $this->dispatchStatement($cursor);

            // Forward-progress guarantee: a statement that consumed nothing
            // would loop forever. The token was already diagnosed.
            if ($cursor->position === $before && !$cursor->isAtEnd()) {
                $cursor->advance();
            }

            // A `&` operand, an append or a list() the statement left untaken (ADR-016).
            if ($this->writes->pending !== []) {
                $this->writes->settle($cursor);
            }

            // No construct inside a statement starts at its first token, so
            // its comments are still there, keyed by that token's index.
            if ($node !== null && isset($this->comments->byToken[$before])) {
                $node = $node->withAttribute('comments', $this->comments->take($before));
            }

            $budget?->observe($node);

            return $node;
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function dispatchStatement(TokenCursor $cursor): ?Node
    {
        $kind = $cursor->kinds[$cursor->position] ?? $cursor->tokenKind();
        $next = $cursor->peekKind(1);

        return match ($kind->name) {
            'OpenTag', 'OpenTagShort', 'CloseTag' => $this->skipTag($cursor),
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
            'KwReadonly'     => \in_array(needle: $next, haystack: [TokenKind::KwClass, TokenKind::KwFinal, TokenKind::KwAbstract], strict: true)
                ? $this->parseClassLike($cursor, [])
                : $this->parseExpressionStatement($cursor),
            'KwEnum'         => ExpressionParser::isIdentifierLike($cursor->reread(1)) && $cursor->peekKind(2) !== TokenKind::LeftParen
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
            'Identifier'     => $this->parseNamedStatement(cursor: $cursor, next: $next),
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
        $this->reportOutsideTopLevel(cursor: $cursor, message: '__HALT_COMPILER() can only be used from the outermost scope');
        $start = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $cursor->expectKind(TokenKind::RightParen);

        if (!$cursor->accept(TokenKind::CloseTag)) {
            $this->endStatement($cursor);
        }

        $span      = $cursor->join($start, $cursor->previousHandle());
        $remaining = $cursor->check(TokenKind::InlineHtml) ? $cursor->consumeLexeme() : '';

        return new HaltCompilerNode(remaining: $remaining, nodeSpan: $span);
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
        $kind = $cursor->kinds[$cursor->position] ?? $cursor->tokenKind();

        if ($kind === TokenKind::Semicolon) {
            $cursor->advance();

            return;
        }

        if ($kind === TokenKind::CloseTag || $kind === TokenKind::Eof) {
            return;
        }

        $this->recovery->recover(cursor: $cursor, bag: $this->bag, code: DiagnosticCode::MISSING_SEMICOLON, expected: [TokenKind::Semicolon]);
        (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Semicolon && $cursor->step());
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
        $tokenSpan     = $cursor->consumeHandle();
        $condition = $this->parseCondition($cursor);
        $isAlt     = ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Colon;
        $then      = $this->parseBody($cursor, [TokenKind::KwElseif, TokenKind::KwElse, TokenKind::KwEndIf]);
        $elseIfs   = [];
        $else      = null;

        while (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::KwElseif) {
            $keywordSpan   = $cursor->consumeHandle();
            $elseCond  = $this->parseCondition($cursor);
            $elseBody  = $this->parseBody($cursor, [TokenKind::KwElseif, TokenKind::KwElse, TokenKind::KwEndIf]);
            $elseIfs[] = new IfNode(condition: $elseCond, thenBranch: $elseBody, elseIfClauses: [], elseBranch: null, nodeSpan: $cursor->join($keywordSpan, $elseBody->extent()));
        }

        if ((($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::KwElse && $cursor->step())) {
            // `else if (…)` (two words) parses as an else whose body is an if
            $else = $this->parseBody($cursor, [TokenKind::KwEndIf]);
        }

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndIf);
            $this->endStatement($cursor);
        }

        return new IfNode(condition: $condition, thenBranch: $then, elseIfClauses: $elseIfs, elseBranch: $else, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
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

        return new WhileNode(condition: $condition, body: $body, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseDoWhile(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $body  = $this->parseStatement($cursor) ?? new NopNode($cursor->spanOf($tokenSpan));
        $cursor->expectKind(TokenKind::KwWhile);
        $condition = $this->parseCondition($cursor);
        $this->endStatement($cursor);

        return new DoWhileNode(body: $body, condition: $condition, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseFor(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $cursor->expectKind(TokenKind::LeftParen);
        $init = $this->parseExpressionList(cursor: $cursor, end: TokenKind::Semicolon, allowVoid: true);
        $cursor->expectKind(TokenKind::Semicolon);
        $condition = $this->parseExpressionList(cursor: $cursor, end: TokenKind::Semicolon, allowVoid: true);
        $this->checkForCondition($condition);
        $cursor->expectKind(TokenKind::Semicolon);
        $step = $this->parseExpressionList(cursor: $cursor, end: TokenKind::RightParen, allowVoid: true);
        $cursor->expectKind(TokenKind::RightParen);

        $isAlt = $cursor->check(TokenKind::Colon);
        $body  = $this->parseBody($cursor, [TokenKind::KwEndFor]);

        if ($isAlt) {
            $cursor->expectKind(TokenKind::KwEndFor);
            $this->endStatement($cursor);
        }

        return new ForStmtNode(init: $init, condition: $condition, step: $step, body: $body, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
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

        return new ForEachNode(iterable: $iterable, keyVariable: $key, valueVariable: $value, body: $body, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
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
            $cases[] = self::withComments(new SwitchCaseNode(test: $test, body: $body, nodeSpan: $cursor->join($caseStart, $cursor->previousHandle())), $this->comments->take($first));
        }

        $cursor->expectKind($end);

        if ($isAlt) {
            $this->endStatement($cursor);
        }

        return new SwitchNode(discriminant: $subject, cases: $cases, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseBreakContinue(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $depth = $this->atStatementEnd($cursor) ? null : $this->expr->parse($cursor);
        $this->endStatement($cursor);
        $span = $cursor->join($token->span, $cursor->previousHandle());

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
        $node = new ReturnNode($value, $cursor->join($tokenSpan, $cursor->previousHandle()));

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

        return new EchoNode($exprs, $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseTry(TokenCursor $cursor): Node
    {
        $tokenSpan   = $cursor->consumeHandle();
        $try     = $this->parseBlockStatement($cursor);
        $catches = [];

        while ($cursor->check(TokenKind::KwCatch)) {
            $keyword = $cursor->consume();
            $cursor->expectKind(TokenKind::LeftParen);
            $types = [$this->expr->parseClassName($cursor)];

            while ($cursor->accept(TokenKind::Pipe)) {
                $types[] = $this->expr->parseClassName($cursor);
            }

            // PHP 8.0: the variable is optional (`catch (E)`)
            $variable = $cursor->check(TokenKind::Variable) ? $cursor->consumeLexeme() : null;
            $cursor->expectKind(TokenKind::RightParen);
            $body      = $this->parseBlockStatement($cursor);
            $catches[] = new CatchNode(types: $types, variable: $variable, body: $body, nodeSpan: Span::merge($keyword->span, $body->extent()));
        }

        $finally = null;

        if ($cursor->check(TokenKind::KwFinally)) {
            $keyword = $cursor->consume();
            $body    = $this->parseBlockStatement($cursor);
            $finally = new FinallyNode($body, Span::merge($keyword->span, $body->span()));
            $this->deprecations->noteFinally($body);
        }

        return new TryCatchNode(tryBlock: $try, catchClauses: $catches, finallyBlock: $finally, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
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

        return new ThrowNode($expr, $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseGoto(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $label = $this->expr->parseName($cursor);
        $this->endStatement($cursor);

        return new GotoNode($label, $cursor->join($tokenSpan, $cursor->previousHandle()));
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

        $cursor->expectKind(TokenKind::RightParen);
        $statements = [];
        $hasBody = false;

        if ($cursor->check(TokenKind::LeftBrace)) {
            $hasBody = true;
            $block      = $this->parseBlockStatement($cursor);
            $statements = $block instanceof BlockNode ? $block->statements() : [];
        } elseif ($cursor->accept(TokenKind::Colon)) {
            $hasBody = true;
            $statements = $this->parseStatementsUntil($cursor, [TokenKind::KwEndDeclare]);
            $cursor->expectKind(TokenKind::KwEndDeclare);
            $this->endStatement($cursor);
        } else {
            $this->endStatement($cursor);
        }

        return new DeclareNode(directives: $directives, statements: $statements, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()), hasBody: $hasBody);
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

        return new UnsetNode($vars, $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseGlobal(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        foreach ($vars as $var) {
            $this->writes->checkGlobal($var, $cursor);
        }

        return new GlobalNode($vars, $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private function parseStaticVariables(TokenCursor $cursor): Node
    {
        $tokenSpan = $cursor->consumeHandle();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        foreach ($vars as $var) {
            $this->writes->checkStatic($var, $cursor);
        }

        return new StaticVarNode(\array_map(self::staticVariable(...), $vars), $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    private static function staticVariable(Node $item): Node
    {
        if ($item instanceof VariableNode) {
            return new StaticVariableNode(variable: $item, default: null, nodeSpan: $item->extent());
        }

        if ($item instanceof AssignNode && $item->operator() === TokenKind::Assign) {
            $target = $item->target();

            if ($target instanceof VariableNode) {
                return new StaticVariableNode(variable: $target, default: $item->value(), nodeSpan: $item->extent());
            }
        }

        return $item;
    }

    // ── Namespaces, imports and constants ────────────────────────────────

    private function parseNamespace(TokenCursor $cursor): Node
    {
        $this->reportOutsideTopLevel(cursor: $cursor, message: 'A namespace declaration is only allowed at the top level');

        if ($this->topDepth !== 1) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Namespace declarations cannot be nested', span: $cursor->currentSpan());
        }

        $tokenSpan = $cursor->consumeHandle();
        $name      = $this->parseNamespaceName($cursor);

        $statements      = [];
        $braced          = $cursor->check(TokenKind::LeftBrace);
        $this->namespace = $name ?? '';
        $this->deprecations->enterNamespace();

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

        $node = new NamespaceNode(name: $name, statements: $statements, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));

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
        $this->reportOutsideTopLevel(cursor: $cursor, message: "A 'use' import is only allowed at the top level");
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
                $uses   = [...$uses, ...$this->parseGroupUseItems(cursor: $cursor, prefix: $prefix, type: $type, typed: $typed !== null)];

                break;
            }

            $alias  = $this->parseUseAlias($cursor);
            $use    = new UseNode(name: $name, alias: $alias, type: $type, nodeSpan: $cursor->join($nameSpan, $cursor->previousHandle()));
            $uses[] = $use;
            $bound  = self::boundName($name, $alias);
            $this->deprecations->import($use, $bound);

            if (isset(Deprecations::ALIASES[$type][\strtolower($bound)])) {
                $this->deprecations->noteUse($use, $bound);
            }
        } while ($cursor->accept(TokenKind::Comma));

        $this->endStatement($cursor);
        $span = $cursor->join($tokenSpan, $cursor->previousHandle());

        if ($prefix === '' && \count($uses) === 1) {
            return $uses[0];
        }

        return new UseGroupNode(prefix: $prefix, uses: $uses, nodeSpan: $span);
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
            $use = $this->parseGroupUseItem(cursor: $cursor, prefix: $prefix, type: $typed ? $type : ($this->parseUseType($cursor) ?? $type));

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

        if (!TokenClass::isClassName($kind) || $kind === TokenKind::FullyQualifiedName || TokenClass::isRelativeName($item)) {
            $token = $cursor->reread();
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected name in group use, got '{$token->lexeme}'", span: $token->span);

            return null;
        }

        $itemSpan = $cursor->consumeHandle();
        $alias    = $this->parseUseAlias($cursor);
        $use      = new UseNode(name: $prefix . $item, alias: $alias, type: $type, nodeSpan: $cursor->join($itemSpan, $cursor->previousHandle()));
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

        $kind = $cursor->kind();

        return $this->declaredName(cursor: $cursor, valid: $kind === TokenKind::Identifier || $kind === TokenKind::KwEnum, what: 'alias');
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
        $this->reportOutsideTopLevel(cursor: $cursor, message: "A 'const' declaration is only allowed at the top level");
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
        $node = new ConstNode(constants: $constants, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()), attributeGroups: $groups);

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
        $expr = $this->expr->parse($cursor)->withAttribute('attributeGroups', $groups);
        $this->endStatement($cursor);

        return new ExpressionStmtNode($expr, $expr->extent());
    }

    private function isFunctionDeclaration(TokenCursor $cursor): bool
    {
        $offset = $cursor->peekKind(1) === TokenKind::Ampersand ? 2 : 1;

        return TokenClass::isLabel($cursor->peekLexeme($offset))
            && $cursor->peekKind($offset + 1) === TokenKind::LeftParen;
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
        $name       = $this->declaredName(cursor: $cursor, valid: TokenClass::isFunctionName($cursor->kind()), what: 'function name');

        if (isset(Deprecations::FUNCTION_NAMES[\strtolower($name)])) {
            $this->deprecations->noteFunctionName($name, $cursor);
        }

        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;

        $this->deprecations->noteReference($byRef, $returnType);

        $outer      = $this->deprecations->structor === null ? null : $this->deprecations->enterFunction(null);
        $function   = $this->writes->enterFunction($byRef);
        $body       = $this->parseBlockStatement($cursor);
        $this->writes->leaveFunction($function, $cursor);

        if ($outer !== null) {
            $this->deprecations->leave($outer);
        }

        return new FunctionNode(name: $name, params: $params, returnType: $returnType, body: $body, returnsRef: $byRef, attributeGroups: $groups, nodeSpan: $cursor->join($tokenSpan, $body->extent()));
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseClassLike(TokenCursor $cursor, array $groups): Node
    {
        $start      = $cursor->currentHandle();
        $isAbstract = false;
        $isFinal    = false;
        $isReadonly = false;

        while (\in_array(needle: $cursor->kind(), haystack: [TokenKind::KwAbstract, TokenKind::KwFinal, TokenKind::KwReadonly], strict: true)) {
            match ($cursor->consume()->kind) {
                TokenKind::KwAbstract => $isAbstract = true,
                TokenKind::KwFinal    => $isFinal = true,
                default               => $isReadonly = true,
            };
        }

        $keyword = $cursor->kind();

        if (\in_array(needle: $keyword, haystack: [TokenKind::KwClass, TokenKind::KwInterface, TokenKind::KwTrait, TokenKind::KwEnum], strict: true)) {
            $cursor->advance();
        } else {
            $found = $cursor->reread();
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected 'class', got '{$found->lexeme}'", span: $found->span);
            $keyword = TokenKind::KwClass;
        }

        $nameKind = $cursor->kind();
        $name     = '';

        $kind = self::CLASS_KINDS[$keyword->name];

        if ($nameKind === TokenKind::Identifier || $nameKind === TokenKind::KwEnum) {
            $name = $cursor->consumeLexeme();
        } else {
            $cursor->expectKind(TokenKind::Identifier);
        }

        $lower = \strtolower($name);

        if (isset(Deprecations::CLASS_NAMES[$lower])) {
            $this->deprecations->noteClassName(kind: $kind, lower: $lower, cursor: $cursor);
        }

        // What PHP names the declaration in its messages: with its namespace.
        $class = $this->namespace === '' ? $name : $this->namespace . '\\' . $name;

        switch ($keyword) {
            case TokenKind::KwInterface:
                $extends = $cursor->accept(TokenKind::KwExtends) ? $this->parseNameList($cursor) : [];
                $members = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new InterfaceNode(name: $name, extends: $extends, members: $members, attributeGroups: $groups, nodeSpan: $cursor->join($start, $cursor->previousHandle()));

            case TokenKind::KwTrait:
                $members = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new TraitNode(name: $name, members: $members, attributeGroups: $groups, nodeSpan: $cursor->join($start, $cursor->previousHandle()));

            case TokenKind::KwEnum:
                $scalar     = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;
                $implements = $cursor->accept(TokenKind::KwImplements) ? $this->parseNameList($cursor) : [];
                $members    = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                return new EnumNode(name: $name, scalarType: $scalar, implements: $implements, members: $members, attributeGroups: $groups, nodeSpan: $cursor->join($start, $cursor->previousHandle()));

            default:
                $extends    = $cursor->accept(TokenKind::KwExtends) ? $this->expr->parseClassName($cursor) : null;
                $implements = $cursor->accept(TokenKind::KwImplements) ? $this->parseNameList($cursor) : [];
                $members    = $this->parseClassMembers($cursor, $this->deprecations->enterClass($kind, $class));

                if ($isReadonly && Php85CompatibilityRules::hasReadonlyClassDefault($members)) {
                    $this->expr->notePhp86Syntax();
                }

                return new ClassNode(
                    name: $name,
                    isAbstract: $isAbstract,
                    isFinal: $isFinal,
                    isReadonly: $isReadonly,
                    extends: $extends,
                    implements: $implements,
                    members: $members,
                    attributeGroups: $groups,
                    nodeSpan: $cursor->join($start, $cursor->previousHandle()),
                );
        }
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

    /** @return list<Node> */
    private function parseNameList(TokenCursor $cursor): array
    {
        $names = [];

        do {
            $names[] = $this->expr->parseClassName($cursor);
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
            $cursor->check(TokenKind::KwConst)    => $this->parseClassConstants(cursor: $cursor, m: $modifiers, groups: $groups, start: $start),
            $cursor->check(TokenKind::KwFunction) => [$this->parseMethod(cursor: $cursor, m: $modifiers, groups: $groups, start: $start)],
            default                               => $this->parseProperties(cursor: $cursor, m: $modifiers, groups: $groups, start: $start),
        };

        // No visibility keyword → implicitly public. Recorded as metadata so
        // printers can round-trip the source (`const X`, `function f()`).
        if ($modifiers['visibility'] === null) {
            $nodes = \array_map(static fn(Node $n): Node => $n->withAttribute('implicitVisibility', true), $nodes);
        }

        return $nodes;
    }

    /** @return Modifiers */
    private function parseModifiers(TokenCursor $cursor): array
    {
        $m    = self::NO_MODIFIERS;
        $kind = ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind());

        // Each round reads the token twice, as the streaming cursor counts
        // it: once to record the modifier, once to decide whether to go on.
        while (true) {
            match ($kind->name) {
                'KwPublic'       => $m['visibility'] = Visibility::Public,
                'KwProtected'    => $m['visibility'] = Visibility::Protected,
                'KwPrivate'      => $m['visibility'] = Visibility::Private,
                'KwPublicSet'    => $m['write'] = Visibility::Public,
                'KwProtectedSet' => $m['write'] = Visibility::Protected,
                'KwPrivateSet'   => $m['write'] = Visibility::Private,
                'KwStatic'       => $m['static'] = true,
                'KwAbstract'     => $m['abstract'] = true,
                'KwFinal'        => $m['final'] = true,
                'KwReadonly'     => $m['readonly'] = true,
                default                   => null,
            };

            if (!isset(self::MODIFIERS[($cursor->kinds[$cursor->position] ?? $cursor->tokenKind())->name])) {
                return $m;
            }

            $cursor->advance();
            $kind = ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind());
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
        $name       = $this->declaredName(cursor: $cursor, valid: ($cursor->kinds[$cursor->position] ?? null) === TokenKind::Identifier || TokenClass::isLabel($cursor->lexeme()), what: 'method name'); // semi-reserved words allowed (PHP ≥ 7.0)
        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->accept(TokenKind::Colon) ? $this->parseTypeDeclaration($cursor) : null;
        $body       = null;

        $this->deprecations->noteReference($byRef, $returnType);

        $lower      = \strtolower($name);

        if ($cursor->check(TokenKind::LeftBrace)) {
            // A constructor's or destructor's body is entered for its returns and yields.
            $structor = Deprecations::STRUCTORS[$lower] ?? null;
            $outer    = $structor === null ? null : $this->deprecations->enterFunction($structor);
            $function = $this->writes->enterFunction($byRef);
            $body     = $this->parseBlockStatement($cursor);
            $this->writes->leaveFunction($function, $cursor);

            if ($outer !== null) {
                $this->deprecations->leave($outer);
            }
        } else {
            $this->endStatement($cursor); // abstract or interface method
        }

        $method = new MethodNode(
            name: $name,
            visibility: $m['visibility'] ?? Visibility::Public,
            isStatic: $m['static'],
            isAbstract: $m['abstract'],
            isFinal: $m['final'],
            returnsRef: $byRef,
            params: $params,
            returnType: $returnType,
            body: $body,
            attributeGroups: $groups,
            nodeSpan: $cursor->join($start, $cursor->previousHandle()),
        );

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
            // Semi-reserved words are valid constant names, except `class`.
            $candidate = $cursor->kind();
            $name      = $this->declaredName(cursor: $cursor, valid: TokenClass::isLabel($cursor->rereadLexeme()) && $candidate !== TokenKind::KwClass, what: 'constant name');
            $cursor->expectKind(TokenKind::Assign);
            $value    = $this->expr->parse($cursor);
            $constant = new ClassConstantNode(
                visibility: $m['visibility'] ?? Visibility::Public,
                name: $name,
                value: $value,
                type: $type,
                isFinal: $m['final'],
                nodeSpan: Span::merge($start, $value->extent()),
                attributeGroups: $groups,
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
            $hooks   = $cursor->check(TokenKind::LeftBrace) ? $this->parsePropertyHooks($cursor) : [];
            if ($m['readonly'] && $default !== null) {
                $this->expr->notePhp86Syntax();
            }
            $nodes[] = new PropertyNode(
                visibility: $m['visibility'] ?? Visibility::Public,
                writeVisibility: $m['write'],
                isReadonly: $m['readonly'],
                isStatic: $m['static'],
                type: $type,
                name: \substr($var, 1),
                default: $default,
                hooks: $hooks,
                attributeGroups: $groups,
                nodeSpan: $cursor->join($start, $cursor->previousHandle()),
                isAbstract: $m['abstract'],
                isFinal: $m['final'],
            );

            if ($hooks !== []) {
                return $nodes; // a hooked property ends at its closing brace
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

    /** @return list<PropertyHookNode> */
    private function parsePropertyHooks(TokenCursor $cursor): array
    {
        $cursor->advance(); // {
        $hooks = [];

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

        return $hooks;
    }

    /** SPEC-002 PropertyHook: [attrs] [final] [&] (get|set) [(param)] body */
    private function parsePropertyHook(TokenCursor $cursor): ?PropertyHookNode
    {
        $first   = $cursor->position;
        $groups  = $this->parseAttributeGroups($cursor);
        $after   = $cursor->position;
        $start   = $cursor->currentHandle();
        $isFinal = $cursor->accept(TokenKind::KwFinal);
        $byRef   = $cursor->accept(TokenKind::Ampersand);
        $word    = \strtolower($cursor->lexeme());

        if ($word !== 'get' && $word !== 'set') {
            $cursor->expectKind(TokenKind::KwGet);

            return null;
        }

        $cursor->advance();
        $kind  = $word === 'set' ? PropertyHookKind::Set : ($byRef ? PropertyHookKind::GetByRef : PropertyHookKind::Get);
        $param = null;

        if ($cursor->check(TokenKind::LeftParen)) {
            $param = $this->parseParameterList($cursor)[0] ?? null;
        }

        $isShort = false;
        $body    = null;

        if ($cursor->accept(TokenKind::DoubleArrow)) {
            $isShort = true;
            $body    = $this->expr->parse($cursor);
            $this->endStatement($cursor);
        } elseif ($cursor->check(TokenKind::LeftBrace)) {
            $body = $this->parseBlockStatement($cursor);
        } else {
            $this->endStatement($cursor); // abstract hook: `get;`
        }

        // Recovery may retain an unconsumed token as an ErrorNode. Include
        // structural children, not just the range of consumed tokens.
        $span = self::spanIncludingChildren($cursor->join($start, $cursor->previousHandle()), [...$groups, $param, $body]);

        $hook = self::withComments(new PropertyHookNode(hookKind: $kind, isFinal: $isFinal, isAbstract: $body === null, isShort: $isShort, param: $param, body: $body, nodeSpan: $span), $this->commentsAround($first, $after));

        return $groups === [] ? $hook : $hook->withAttribute('attributeGroups', $groups);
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
            $comments = [...$comments, ...$this->comments->take($cursor->position)];
            $groups[] = $this->parseAttributeGroup($cursor);
        }

        $after  = $cursor->position;
        $start  = $cursor->currentHandle();
        $m      = $this->parseModifiers($cursor); // constructor promotion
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
        $hooks    = $cursor->check(TokenKind::LeftBrace) ? $this->parsePropertyHooks($cursor) : [];

        $param = new ParamNode(
            type: $type,
            name: $name,
            default: $default,
            variadic: $variadic,
            byRef: $byRef,
            visibility: $m['visibility'],
            isReadonly: $m['readonly'],
            hooks: $hooks,
            nodeSpan: $cursor->join($start, $cursor->previousHandle()),
            writeVisibility: $m['write'],
            attributeGroups: $groups,
            isFinal: $m['final'],
        );

        $buffer = $this->comments;

        for ($at = $after; $at <= $last; ++$at) {
            if (isset($buffer->byToken[$at])) {
                $comments = [...$comments, ...$buffer->take($at)];
            }
        }

        if (isset($buffer->byToken[$end])) {
            $comments = [...$comments, ...$buffer->take($end)];
        }

        return $comments === [] ? $param : $param->withAttribute('comments', $comments);
    }

    private function parseTraitUse(TokenCursor $cursor): Node
    {
        $tokenSpan       = $cursor->consumeHandle();
        $traits      = $this->parseNameList($cursor);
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

        return new TraitUseNode(traits: $traits, adaptations: $adaptations, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));
    }

    /** `T::m insteadof U, V;` or `[T::]m as [visibility|final] [alias];` */
    private function parseTraitAdaptation(TokenCursor $cursor): Node
    {
        $start = $cursor->currentHandle();
        $trait = null;

        if ($cursor->peekKind(1) === TokenKind::DoubleColon) {
            $trait = $this->expr->parseClassName($cursor);
            $cursor->advance();
        }

        $method = $this->declaredName(cursor: $cursor, valid: TokenClass::isLabel($cursor->lexeme()), what: 'method name');

        if ($trait !== null && $cursor->accept(TokenKind::KwInsteadof)) {
            $insteadof = $this->parseNameList($cursor);
            $this->endStatement($cursor);

            return new TraitPrecedenceNode(trait: $trait, method: $method, insteadof: $insteadof, nodeSpan: $cursor->join($start, $cursor->previousHandle()));
        }

        $cursor->expectKind(TokenKind::KwAs);
        $visibility = self::visibilityOf($cursor->kind());

        if ($visibility !== null) {
            $cursor->advance();
        }

        $final = $visibility === null && $cursor->accept(TokenKind::KwFinal);
        $alias = $cursor->check(TokenKind::Semicolon) ? null : $this->declaredName(cursor: $cursor, valid: TokenClass::isLabel($cursor->lexeme()), what: 'alias');
        $this->endStatement($cursor);

        return new TraitAliasNode(
            trait: $trait,
            method: $method,
            visibility: $visibility,
            isFinal: $final,
            alias: $alias,
            nodeSpan: $cursor->join($start, $cursor->previousHandle()),
        );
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

        $case = new EnumCaseNode(name: $name, value: $value, attributeGroups: $groups, nodeSpan: $cursor->join($tokenSpan, $cursor->previousHandle()));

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

        // `A&B $x` is an intersection; `A &$x` is a by-reference parameter
        while (($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Ampersand
            && !\in_array(needle: $cursor->peekKind(1), haystack: [TokenKind::Variable, TokenKind::Ellipsis], strict: true)) {
            $cursor->advance();
            $parts[] = $this->parseTypeAtom($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = \implode('&', \array_map(self::typeText(...), $parts));

        return new TypeNode(name: $text, isNullable: false, isUnion: false, isIntersection: true, parts: $parts, nodeSpan: $cursor->join($start, $parts[\count($parts) - 1]->extent()));
    }

    private function parseTypeAtom(TokenCursor $cursor): Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        $budget?->enter($cursor->previousSpan());
        ++$this->depth;

        try {
            $node = $this->parseTypeAtomAt($cursor);
            $budget?->observe($node);

            return $node;
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseTypeAtomAt(TokenCursor $cursor): Node
    {
        $kind = ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind());

        if ($kind === TokenKind::LeftParen) {
            // DNF group (PHP 8.2): (A&B)|null
            $cursor->advance();
            $open  = $cursor->previousHandle();
            $inner = $this->parseIntersectionType($cursor);
            $close = $cursor->expectHandle(TokenKind::RightParen);

            return $inner->withAttribute('parenthesized', true)->withAttribute('parenthesizedSpan', $cursor->join($open, $close));
        }

        if (TokenClass::isType($kind)) {
            $type = new TypeNode(name: $cursor->rereadLexeme(), isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $cursor->consumeSpan());
            $this->deprecations->noteTypeName(type: $type, namespace: $this->namespace);

            return $type;
        }

        $cursor->expectKind(TokenKind::Identifier);
        $token = $cursor->reread();

        return new ErrorNode(nodeSpan: $token->span, message: "Expected type, got '{$token->lexeme}'", code: DiagnosticCode::UNEXPECTED_TOKEN, expected: []);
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

        $node = new CastNode(castKind: TokenKind::CastVoid, operand: $operand, nodeSpan: Span::merge($cast, $operand->extent()));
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
