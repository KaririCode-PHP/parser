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
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\Pratt\ExpressionParser;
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
 */
final class PhpParser implements Parser, StatementContext
{
    private readonly PhpLexer $lexer;

    private readonly ExpressionParser $expr;

    private DiagnosticBag $bag;

    private ErrorRecovery $recovery;

    /** Statements entered and not yet left (ErrorRecovery::MAX_DEPTH). */
    private int $depth = 0;

    private bool $parsing = false;

    private const int MAX_INDEXED_SOURCE_BYTES = 65536;
    private const int MAX_INDEXED_TOKENS = 16384;

    private float $lexMs = 0.0;

    public function __construct(
        private readonly ?Binder      $binder = null,
        private readonly ?TypeChecker $typeChecker = null,
        private readonly AstCache     $cache = new AstCache(),
    ) {
        $this->lexer    = new PhpLexer();
        $this->expr     = new ExpressionParser($this);
        $this->bag      = new DiagnosticBag();
        $this->recovery = new ErrorRecovery();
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

            $needs85 = $config->targetVersion !== PhpVersion::Php86;
            if ($config->targetVersion === PhpVersion::Php84) {
                $this->bag->clearCascade();
                if ($budget === null) {
                    $needs85 = Php84CompatibilityRules::checkAndDetect85(node: $ast, bag: $this->bag);
                } else {
                    Php84CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);
                }
            }

            if ($needs85) {
                $this->bag->clearCascade();
                Php85CompatibilityRules::check(node: $ast, bag: $this->bag, budget: $budget);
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
        $t0 = hrtime(true);
        $ast = $optimize ? $this->cache->get($source) : null;
        $optimizeMs = self::elapsedMs($t0);

        if ($ast === null) {
            $this->lexMs = 0.0;
            $cursor = $budget === null && \strlen($source) <= self::MAX_INDEXED_SOURCE_BYTES
                ? $this->tryIndexedCursor($source) : null;
            if ($cursor === null) {
                // Retain the original generator in this frame through resource
                // exhaustion and unwind, rather than transferring ownership
                // of a nested generator chain from a helper.
                $tokens = $this->timedTokens($this->lexer->tokens(source: $source, bag: $this->bag, budget: $budget));
                $cursor = new TokenCursor(generator: $budget === null ? $tokens : $budget->tokens($tokens), bag: $this->bag, budget: $budget, retainHistory: false);
            }
            $lexBeforeParse = $this->lexMs;

            $t0 = hrtime(true);
            $ast = $this->parseProgram($cursor);
            $timings[PassKind::Lex->name] = $this->lexMs;
            $timings[PassKind::Parse->name] = max(0.0, self::elapsedMs($t0) - ($this->lexMs - $lexBeforeParse));

            if ($optimize && $this->bag->isEmpty()) {
                $t0 = hrtime(true);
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
     * The indexed fast path is bounded and transactional. If lexical analysis
     * emits any diagnostic, discard the probe and replay the original stream:
     * lexer/parser cascade ordering must remain unchanged.
     */
    private function tryIndexedCursor(string $source): ?TokenCursor
    {
        $start = hrtime(true);
        $probe = new DiagnosticBag();
        $tokens = [];
        foreach ($this->lexer->tokens(source: $source, bag: $probe) as $token) {
            if (\count($tokens) === self::MAX_INDEXED_TOKENS) {
                $this->lexMs = self::elapsedMs($start);

                return null;
            }
            $tokens[] = $token;
        }
        $this->lexMs = self::elapsedMs($start);

        return $probe->isEmpty() ? TokenCursor::fromTokens(tokens: $tokens, bag: $this->bag, retainHistory: false) : null;
    }

    /**
     * @param \Generator<int, Token, mixed, void> $tokens
     * @return \Generator<int, Token, mixed, void>
     */
    private function timedTokens(\Generator $tokens): \Generator
    {
        $start = hrtime(true);
        foreach ($tokens as $token) {
            $this->lexMs += self::elapsedMs($start);
            yield $token;
            $start = hrtime(true);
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
            $t0 = hrtime(true);
            $symbols = $this->binder instanceof BudgetAwareBinder
                ? $this->binder->bind(ast: $ast, bag: $this->bag, budget: $budget)
                : $this->binder->bind($ast, $this->bag);
            $timings[PassKind::Bind->name] = self::elapsedMs($t0);
            $budget?->checkpoint($ast->span());

            if ($config->typeCheck && $this->typeChecker !== null) {
                $this->bag->clearCascade();
                $t0 = hrtime(true);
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

    #[\Override]
    public function parseBlockStatement(TokenCursor $cursor): Node
    {
        $open = $cursor->expect(TokenKind::LeftBrace);

        if ($open->kind !== TokenKind::LeftBrace) {
            return new ErrorNode(nodeSpan: $open->span, message: "Expected '{'", code: DiagnosticCode::UNEXPECTED_TOKEN, expected: [TokenKind::LeftBrace]);
        }

        $statements = $this->parseStatementsUntil($cursor, [TokenKind::RightBrace]);
        $close      = $cursor->expect(TokenKind::RightBrace);

        return new BlockNode($statements, Span::merge($open->span, $close->span));
    }

    #[\Override]
    public function parseParameterList(TokenCursor $cursor): array
    {
        if ($cursor->expect(TokenKind::LeftParen)->kind !== TokenKind::LeftParen) {
            return [];
        }

        $params = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $before   = $cursor->position();
            $params[] = $this->parseParameter($cursor);

            if ($cursor->match(TokenKind::Comma) === null || $cursor->position() === $before) {
                break;
            }
        }

        $cursor->expect(TokenKind::RightParen);

        return $params;
    }

    #[\Override]
    public function parseTypeDeclaration(TokenCursor $cursor): Node
    {
        $start = $cursor->current();

        if ($cursor->match(TokenKind::Question) !== null) {
            $inner = $this->parseTypeAtom($cursor);

            return new TypeNode(name: self::typeText($inner), isNullable: true, isUnion: false, isIntersection: false, parts: [], nodeSpan: Span::merge($start->span, $inner->span()));
        }

        $parts = [$this->parseIntersectionType($cursor)];

        while ($cursor->match(TokenKind::Pipe) !== null) {
            $parts[] = $this->parseIntersectionType($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = implode('|', array_map(self::typeText(...), $parts));

        return new TypeNode(name: $text, isNullable: false, isUnion: true, isIntersection: false, parts: $parts, nodeSpan: Span::merge($start->span, $parts[\count($parts) - 1]->span()));
    }

    #[\Override]
    public function parseAttributeGroups(TokenCursor $cursor): array
    {
        $groups = [];

        while ($cursor->check(TokenKind::AttributeStart)) {
            $open  = $cursor->consume();
            $attrs = [];

            while (!$cursor->check(TokenKind::RightBracket) && !$cursor->isAtEnd()) {
                $name = $this->expr->parseClassName($cursor);
                $args = [];
                $end  = $name->span();

                if ($cursor->match(TokenKind::LeftParen) !== null) {
                    $args = $this->expr->parseArgumentList($cursor);
                    $end  = $cursor->expect(TokenKind::RightParen)->span;
                }

                $attrs[] = new AttributeNode(name: $name instanceof NameNode ? $name->name() : '', arguments: $args, nodeSpan: Span::merge($name->span(), $end));

                if ($cursor->match(TokenKind::Comma) === null) {
                    break;
                }
            }

            $close    = $cursor->expect(TokenKind::RightBracket);
            $groups[] = new AttributeGroupNode($attrs, Span::merge($open->span, $close->span));
        }

        return $groups;
    }

    #[\Override]
    public function parseClassBody(TokenCursor $cursor): array
    {
        if ($cursor->expect(TokenKind::LeftBrace)->kind !== TokenKind::LeftBrace) {
            return [];
        }

        $members = [];

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $before = $cursor->position();

            foreach ($this->parseClassMember($cursor) as $member) {
                $members[] = $member;
            }

            if ($cursor->position() === $before) {
                $this->skipUnexpected($cursor);
            }
        }

        $cursor->expect(TokenKind::RightBrace);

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

        while (!$cursor->isAtEnd() && !$cursor->current()->isOneOf(...$terminators)) {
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

        $budget = $cursor->budget();
        $budget?->enter($cursor->previous()->span);
        ++$this->depth;

        try {
            $node = $this->parseStatementAt($cursor);
            $cursor->budget()?->observe($node);

            return $node;
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseStatementAt(TokenCursor $cursor): ?Node
    {
        $before    = $cursor->position();
        $statement = $this->dispatchStatement($cursor);

        // Forward-progress guarantee: a statement that consumed nothing
        // would loop forever. The token was already diagnosed.
        if ($cursor->position() === $before && !$cursor->isAtEnd()) {
            $cursor->consume();
        }

        return $statement;
    }

    private function dispatchStatement(TokenCursor $cursor): ?Node
    {
        $token = $cursor->current();
        $next  = $cursor->peek(1);

        return match ($token->kind) {
            TokenKind::OpenTag, TokenKind::OpenTagShort, TokenKind::CloseTag => $this->skipTag($cursor),
            TokenKind::InlineHtml     => new InlineHtmlNode($token->lexeme, $cursor->consume()->span),
            TokenKind::OpenTagWithEcho => $this->parseEcho($cursor),
            TokenKind::Semicolon      => new NopNode($cursor->consume()->span),
            TokenKind::LeftBrace      => $this->parseBlockStatement($cursor),
            TokenKind::RightBrace, TokenKind::RightParen, TokenKind::RightBracket
                                      => $this->skipUnexpected($cursor),
            TokenKind::AttributeStart => $this->parseAttributedStatement($cursor),
            TokenKind::KwNamespace    => $next->kind === TokenKind::Backslash
                ? $this->parseExpressionStatement($cursor)
                : $this->parseNamespace($cursor),
            TokenKind::KwUse          => $this->parseUse($cursor),
            TokenKind::KwConst        => $this->parseConst($cursor),
            TokenKind::KwFunction     => $this->isFunctionDeclaration($cursor)
                ? $this->parseFunctionDeclaration($cursor, [])
                : $this->parseExpressionStatement($cursor),
            TokenKind::KwAbstract, TokenKind::KwFinal, TokenKind::KwClass,
            TokenKind::KwInterface, TokenKind::KwTrait
                                      => $this->parseClassLike($cursor, []),
            TokenKind::KwReadonly     => $next->isOneOf(TokenKind::KwClass, TokenKind::KwFinal, TokenKind::KwAbstract)
                ? $this->parseClassLike($cursor, [])
                : $this->parseExpressionStatement($cursor),
            TokenKind::KwEnum         => ExpressionParser::isIdentifierLike($next) && $cursor->peek(2)->kind !== TokenKind::LeftParen
                ? $this->parseClassLike($cursor, [])
                : $this->parseExpressionStatement($cursor),
            TokenKind::KwIf           => $this->parseIf($cursor),
            TokenKind::KwWhile        => $this->parseWhile($cursor),
            TokenKind::KwDo           => $this->parseDoWhile($cursor),
            TokenKind::KwFor          => $this->parseFor($cursor),
            TokenKind::KwForeach      => $this->parseForeach($cursor),
            TokenKind::KwSwitch       => $this->parseSwitch($cursor),
            TokenKind::KwBreak, TokenKind::KwContinue => $this->parseBreakContinue($cursor),
            TokenKind::KwReturn       => $this->parseReturn($cursor),
            TokenKind::KwEcho         => $this->parseEcho($cursor),
            TokenKind::KwTry          => $this->parseTry($cursor),
            TokenKind::KwThrow        => $this->parseThrow($cursor),
            TokenKind::KwGoto         => $this->parseGoto($cursor),
            TokenKind::KwDeclare      => $this->parseDeclare($cursor),
            TokenKind::KwUnset        => $this->parseUnset($cursor),
            TokenKind::KwGlobal       => $this->parseGlobal($cursor),
            TokenKind::KwStatic       => $next->kind === TokenKind::Variable
                ? $this->parseStaticVariables($cursor)
                : $this->parseExpressionStatement($cursor),
            TokenKind::Identifier     => $next->kind === TokenKind::Colon
                ? $this->parseLabel($cursor)
                : $this->parseExpressionStatement($cursor),
            default                   => $this->parseExpressionStatement($cursor),
        };
    }

    private function parseExpressionStatement(TokenCursor $cursor): Node
    {
        $expr = $this->parseDiscardableExpression($cursor);
        $this->endStatement($cursor);

        return new ExpressionStmtNode($expr, $expr->span());
    }

    /** `;`, or an implicit terminator before `?>` / end of file. */
    private function endStatement(TokenCursor $cursor): void
    {
        $token = $cursor->current();

        if ($token->kind === TokenKind::Semicolon) {
            $cursor->consume();

            return;
        }

        if ($token->isOneOf(TokenKind::CloseTag, TokenKind::Eof)) {
            return;
        }

        $this->recovery->recover(cursor: $cursor, bag: $this->bag, code: DiagnosticCode::MISSING_SEMICOLON, expected: [TokenKind::Semicolon]);
        $cursor->match(TokenKind::Semicolon);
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
            $colon      = $cursor->consume();
            $statements = $this->parseStatementsUntil($cursor, $altTerminators);
            $end        = $statements !== [] ? $statements[\count($statements) - 1]->span() : $colon->span;

            return (new BlockNode($statements, Span::merge($colon->span, $end)))->withAttribute('alternativeSyntax', true);
        }

        return $this->parseStatement($cursor) ?? new NopNode($cursor->previous()->span);
    }

    private function parseCondition(TokenCursor $cursor): Node
    {
        $cursor->expect(TokenKind::LeftParen);
        $condition = $this->expr->parse($cursor);
        $cursor->expect(TokenKind::RightParen);

        return $condition;
    }

    private function parseIf(TokenCursor $cursor): Node
    {
        $token     = $cursor->consume();
        $condition = $this->parseCondition($cursor);
        $isAlt     = $cursor->check(TokenKind::Colon);
        $then      = $this->parseBody($cursor, [TokenKind::KwElseif, TokenKind::KwElse, TokenKind::KwEndIf]);
        $elseIfs   = [];
        $else      = null;

        while ($cursor->check(TokenKind::KwElseif)) {
            $keyword   = $cursor->consume();
            $elseCond  = $this->parseCondition($cursor);
            $elseBody  = $this->parseBody($cursor, [TokenKind::KwElseif, TokenKind::KwElse, TokenKind::KwEndIf]);
            $elseIfs[] = new IfNode(condition: $elseCond, thenBranch: $elseBody, elseIfClauses: [], elseBranch: null, nodeSpan: Span::merge($keyword->span, $elseBody->span()));
        }

        if ($cursor->match(TokenKind::KwElse) !== null) {
            // `else if (…)` (two words) parses as an else whose body is an if
            $else = $this->parseBody($cursor, [TokenKind::KwEndIf]);
        }

        if ($isAlt) {
            $cursor->expect(TokenKind::KwEndIf);
            $this->endStatement($cursor);
        }

        return new IfNode(condition: $condition, thenBranch: $then, elseIfClauses: $elseIfs, elseBranch: $else, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseWhile(TokenCursor $cursor): Node
    {
        $token     = $cursor->consume();
        $condition = $this->parseCondition($cursor);
        $isAlt     = $cursor->check(TokenKind::Colon);
        $body      = $this->parseBody($cursor, [TokenKind::KwEndWhile]);

        if ($isAlt) {
            $cursor->expect(TokenKind::KwEndWhile);
            $this->endStatement($cursor);
        }

        return new WhileNode(condition: $condition, body: $body, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseDoWhile(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $body  = $this->parseStatement($cursor) ?? new NopNode($token->span);
        $cursor->expect(TokenKind::KwWhile);
        $condition = $this->parseCondition($cursor);
        $this->endStatement($cursor);

        return new DoWhileNode(body: $body, condition: $condition, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseFor(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $cursor->expect(TokenKind::LeftParen);
        $init = $this->parseExpressionList(cursor: $cursor, end: TokenKind::Semicolon, allowVoid: true);
        $cursor->expect(TokenKind::Semicolon);
        $condition = $this->parseExpressionList(cursor: $cursor, end: TokenKind::Semicolon, allowVoid: true);
        $this->checkForCondition($condition);
        $cursor->expect(TokenKind::Semicolon);
        $step = $this->parseExpressionList(cursor: $cursor, end: TokenKind::RightParen, allowVoid: true);
        $cursor->expect(TokenKind::RightParen);

        $isAlt = $cursor->check(TokenKind::Colon);
        $body  = $this->parseBody($cursor, [TokenKind::KwEndFor]);

        if ($isAlt) {
            $cursor->expect(TokenKind::KwEndFor);
            $this->endStatement($cursor);
        }

        return new ForStmtNode(init: $init, condition: $condition, step: $step, body: $body, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    /** @param list<Node> $condition */
    private function checkForCondition(array $condition): void
    {
        if ($condition === []) {
            return;
        }

        $last = $condition[array_key_last($condition)];

        if ($last instanceof CastNode && $last->castKind() === TokenKind::CastVoid) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Cannot use (void) as the final for-loop condition', span: $last->span());
        }
    }

    private function parseForeach(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $cursor->expect(TokenKind::LeftParen);
        $iterable = $this->expr->parse($cursor);
        $cursor->expect(TokenKind::KwAs);

        $value = $this->expr->parseTarget($cursor);
        $key   = null;

        if ($cursor->match(TokenKind::DoubleArrow) !== null) {
            $key   = $value;
            $value = $this->expr->parseTarget($cursor);
        }

        $cursor->expect(TokenKind::RightParen);
        $isAlt = $cursor->check(TokenKind::Colon);
        $body  = $this->parseBody($cursor, [TokenKind::KwEndForeach]);

        if ($isAlt) {
            $cursor->expect(TokenKind::KwEndForeach);
            $this->endStatement($cursor);
        }

        return new ForEachNode(iterable: $iterable, keyVariable: $key, valueVariable: $value, body: $body, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseSwitch(TokenCursor $cursor): Node
    {
        $token   = $cursor->consume();
        $subject = $this->parseCondition($cursor);
        $isAlt   = $cursor->match(TokenKind::Colon) !== null;

        if (!$isAlt) {
            $cursor->expect(TokenKind::LeftBrace);
        }

        $end = $isAlt ? TokenKind::KwEndSwitch : TokenKind::RightBrace;
        $cursor->match(TokenKind::Semicolon); // legacy `switch ($x) {;`
        $cases = [];

        while (!$cursor->check($end) && !$cursor->isAtEnd()) {
            $caseStart = $cursor->current();

            if ($cursor->match(TokenKind::KwDefault) !== null) {
                $test = null;
            } elseif ($cursor->match(TokenKind::KwCase) !== null) {
                $test = $this->expr->parse($cursor);
            } else {
                $this->skipUnexpected($cursor);

                continue;
            }

            // `case X:` or the legacy `case X;`
            if ($cursor->match(TokenKind::Colon) === null && $cursor->match(TokenKind::Semicolon) === null) {
                $cursor->expect(TokenKind::Colon);
            }

            $body    = $this->parseStatementsUntil($cursor, [TokenKind::KwCase, TokenKind::KwDefault, $end]);
            $cases[] = new SwitchCaseNode(test: $test, body: $body, nodeSpan: Span::merge($caseStart->span, $cursor->previous()->span));
        }

        $cursor->expect($end);

        if ($isAlt) {
            $this->endStatement($cursor);
        }

        return new SwitchNode(discriminant: $subject, cases: $cases, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseBreakContinue(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $depth = $this->atStatementEnd($cursor) ? null : $this->expr->parse($cursor);
        $this->endStatement($cursor);
        $span = Span::merge($token->span, $cursor->previous()->span);

        return $token->kind === TokenKind::KwBreak ? new BreakNode($depth, $span) : new ContinueNode($depth, $span);
    }

    private function parseReturn(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $value = $this->atStatementEnd($cursor) ? null : $this->expr->parse($cursor);
        $this->endStatement($cursor);

        return new ReturnNode($value, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseEcho(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $exprs = [$this->expr->parse($cursor)];

        while ($cursor->match(TokenKind::Comma) !== null) {
            $exprs[] = $this->expr->parse($cursor);
        }

        $this->endStatement($cursor);

        return new EchoNode($exprs, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseTry(TokenCursor $cursor): Node
    {
        $token   = $cursor->consume();
        $try     = $this->parseBlockStatement($cursor);
        $catches = [];

        while ($cursor->check(TokenKind::KwCatch)) {
            $keyword = $cursor->consume();
            $cursor->expect(TokenKind::LeftParen);
            $types = [$this->expr->parseClassName($cursor)];

            while ($cursor->match(TokenKind::Pipe) !== null) {
                $types[] = $this->expr->parseClassName($cursor);
            }

            // PHP 8.0: the variable is optional (`catch (E)`)
            $variable = $cursor->check(TokenKind::Variable) ? $cursor->consume()->lexeme : null;
            $cursor->expect(TokenKind::RightParen);
            $body      = $this->parseBlockStatement($cursor);
            $catches[] = new CatchNode(types: $types, variable: $variable, body: $body, nodeSpan: Span::merge($keyword->span, $body->span()));
        }

        $finally = null;

        if ($cursor->check(TokenKind::KwFinally)) {
            $keyword = $cursor->consume();
            $body    = $this->parseBlockStatement($cursor);
            $finally = new FinallyNode($body, Span::merge($keyword->span, $body->span()));
        }

        return new TryCatchNode(tryBlock: $try, catchClauses: $catches, finallyBlock: $finally, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseThrow(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $expr  = $this->expr->parse($cursor);
        $this->endStatement($cursor);

        return new ThrowNode($expr, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseGoto(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $label = $this->expr->parseName($cursor);
        $this->endStatement($cursor);

        return new GotoNode($label, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseLabel(TokenCursor $cursor): Node
    {
        $name = $cursor->consume();
        $cursor->consume(); // :

        return new LabelNode($name->lexeme, $name->span);
    }

    private function parseDeclare(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $cursor->expect(TokenKind::LeftParen);
        $directives = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $key = $cursor->current();

            if ($key->kind !== TokenKind::Identifier) {
                $cursor->expect(TokenKind::Identifier);

                break;
            }

            $cursor->consume();
            $cursor->expect(TokenKind::Assign);
            $directives[$key->lexeme] = $this->expr->parse($cursor);

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }

            if ($cursor->check(TokenKind::RightParen)) {
                $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Trailing comma is not allowed in declare()', span: $cursor->previous()->span);
            }
        }

        $cursor->expect(TokenKind::RightParen);
        $statements = [];
        $hasBody = false;

        if ($cursor->check(TokenKind::LeftBrace)) {
            $hasBody = true;
            $block      = $this->parseBlockStatement($cursor);
            $statements = $block instanceof BlockNode ? $block->statements() : [];
        } elseif ($cursor->match(TokenKind::Colon) !== null) {
            $hasBody = true;
            $statements = $this->parseStatementsUntil($cursor, [TokenKind::KwEndDeclare]);
            $cursor->expect(TokenKind::KwEndDeclare);
            $this->endStatement($cursor);
        } else {
            $this->endStatement($cursor);
        }

        return new DeclareNode(directives: $directives, statements: $statements, nodeSpan: Span::merge($token->span, $cursor->previous()->span), hasBody: $hasBody);
    }

    private function parseUnset(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $cursor->expect(TokenKind::LeftParen);
        $vars = $this->parseExpressionList($cursor, TokenKind::RightParen);
        $cursor->expect(TokenKind::RightParen);
        $this->endStatement($cursor);

        return new UnsetNode($vars, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseGlobal(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        return new GlobalNode($vars, Span::merge($token->span, $cursor->previous()->span));
    }

    private function parseStaticVariables(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $vars  = $this->parseExpressionList($cursor, TokenKind::Semicolon);
        $this->endStatement($cursor);

        return new StaticVarNode(array_map(self::staticVariable(...), $vars), Span::merge($token->span, $cursor->previous()->span));
    }

    private static function staticVariable(Node $item): Node
    {
        if ($item instanceof VariableNode) {
            return new StaticVariableNode(variable: $item, default: null, nodeSpan: $item->span());
        }

        if ($item instanceof AssignNode && $item->operator() === TokenKind::Assign) {
            $target = $item->target();

            if ($target instanceof VariableNode) {
                return new StaticVariableNode(variable: $target, default: $item->value(), nodeSpan: $item->span());
            }
        }

        return $item;
    }

    // ── Namespaces, imports and constants ────────────────────────────────

    private function parseNamespace(TokenCursor $cursor): Node
    {
        $token = $cursor->consume();
        $name  = null;

        if (ExpressionParser::isNameToken($cursor->current())) {
            $name = ltrim($cursor->consume()->lexeme, '\\');
        }

        if ($name === null && !$cursor->check(TokenKind::LeftBrace)) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected namespace name, got '{$cursor->current()->lexeme}'", span: $cursor->current()->span);
        }

        $statements = [];
        $braced = $cursor->check(TokenKind::LeftBrace);

        if ($braced) {
            $block      = $this->parseBlockStatement($cursor);
            $statements = $block instanceof BlockNode ? $block->statements() : [];
        } else {
            $this->endStatement($cursor);
        }

        $node = new NamespaceNode(name: $name, statements: $statements, nodeSpan: Span::merge($token->span, $cursor->previous()->span));

        return $braced ? $node->withAttribute('bracedNamespace', true) : $node;
    }

    /** `use A;` `use A, B as C;` `use function f;` `use A\{B, function c};` */
    private function parseUse(TokenCursor $cursor): Node
    {
        $token  = $cursor->consume();
        $type   = $this->parseUseType($cursor) ?? 'class';
        $uses   = [];
        $prefix = '';

        do {
            $nameToken = $cursor->current();

            if (!ExpressionParser::isNameToken($nameToken)) {
                $cursor->expect(TokenKind::Identifier);

                break;
            }

            $cursor->consume();
            $name = ltrim($nameToken->lexeme, '\\');

            if (str_ends_with($name, '\\') && $cursor->match(TokenKind::LeftBrace) !== null) {
                $prefix = $name;
                $uses   = [...$uses, ...$this->parseGroupUseItems(cursor: $cursor, prefix: $prefix, type: $type)];

                break;
            }

            $alias  = $this->parseUseAlias($cursor);
            $uses[] = new UseNode(name: $name, alias: $alias, type: $type, nodeSpan: Span::merge($nameToken->span, $cursor->previous()->span));
        } while ($cursor->match(TokenKind::Comma) !== null);

        $this->endStatement($cursor);
        $span = Span::merge($token->span, $cursor->previous()->span);

        if ($prefix === '' && \count($uses) === 1) {
            return $uses[0];
        }

        return new UseGroupNode(prefix: $prefix, uses: $uses, nodeSpan: $span);
    }

    /**
     * The items between the braces of `use Prefix\{A, B as C, function f}`,
     * then the closing brace.
     *
     * @return list<UseNode>
     */
    private function parseGroupUseItems(TokenCursor $cursor, string $prefix, string $type): array
    {
        $uses = [];

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $itemType = $this->parseUseType($cursor) ?? $type;
            $item     = $cursor->current();

            if (!ExpressionParser::isClassNameToken($item)) {
                $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected name in group use, got '{$item->lexeme}'", span: $item->span);

                break;
            }

            $cursor->consume();
            $alias  = $this->parseUseAlias($cursor);
            $uses[] = new UseNode(name: $prefix . $item->lexeme, alias: $alias, type: $itemType, nodeSpan: Span::merge($item->span, $cursor->previous()->span));

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }
        }

        $cursor->expect(TokenKind::RightBrace);

        return $uses;
    }

    private function parseUseAlias(TokenCursor $cursor): ?string
    {
        if ($cursor->match(TokenKind::KwAs) === null) {
            return null;
        }

        return $this->declaredName(cursor: $cursor, valid: $cursor->current()->isOneOf(TokenKind::Identifier, TokenKind::KwEnum), what: 'alias');
    }

    private function parseUseType(TokenCursor $cursor): ?string
    {
        if ($cursor->match(TokenKind::KwFunction) !== null) {
            return 'function';
        }

        if ($cursor->match(TokenKind::KwConst) !== null) {
            return 'const';
        }

        return null;
    }

    private function parseConst(TokenCursor $cursor): Node
    {
        $token     = $cursor->consume();
        $constants = [];

        do {
            $name = $cursor->consume();
            $cursor->expect(TokenKind::Assign);
            $constants[$name->lexeme] = $this->expr->parse($cursor);
        } while ($cursor->match(TokenKind::Comma) !== null);

        $this->endStatement($cursor);

        return new ConstNode($constants, Span::merge($token->span, $cursor->previous()->span));
    }

    // ── Functions and class-likes ────────────────────────────────────────

    private function parseAttributedStatement(TokenCursor $cursor): Node
    {
        $groups = $this->parseAttributeGroups($cursor);
        $token  = $cursor->current();

        if ($token->kind === TokenKind::KwFunction && $this->isFunctionDeclaration($cursor)) {
            return $this->parseFunctionDeclaration($cursor, $groups);
        }

        if ($token->isOneOf(
            TokenKind::KwClass,
            TokenKind::KwInterface,
            TokenKind::KwTrait,
            TokenKind::KwEnum,
            TokenKind::KwAbstract,
            TokenKind::KwFinal,
            TokenKind::KwReadonly,
        )) {
            return $this->parseClassLike($cursor, $groups);
        }

        // `#[Pure] fn () => 1;` — attributes on a closure expression
        $expr = $this->expr->parse($cursor)->withAttribute('attributeGroups', $groups);
        $this->endStatement($cursor);

        return new ExpressionStmtNode($expr, $expr->span());
    }

    private function isFunctionDeclaration(TokenCursor $cursor): bool
    {
        $offset = $cursor->peek(1)->kind === TokenKind::Ampersand ? 2 : 1;

        return ExpressionParser::isIdentifierLike($cursor->peek($offset))
            && $cursor->peek($offset + 1)->kind === TokenKind::LeftParen;
    }

    /** Consumes a declared name if $valid, otherwise reports and yields ''. */
    private function declaredName(TokenCursor $cursor, bool $valid, string $what): string
    {
        $token = $cursor->current();

        if ($valid) {
            return $cursor->consume()->lexeme;
        }

        $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected {$what}, got '{$token->lexeme}'", span: $token->span);

        return '';
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseFunctionDeclaration(TokenCursor $cursor, array $groups): Node
    {
        $token      = $cursor->consume();
        $byRef      = $cursor->match(TokenKind::Ampersand) !== null;
        $name       = $this->declaredName(cursor: $cursor, valid: ExpressionParser::isFunctionNameToken($cursor->current()), what: 'function name');
        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->match(TokenKind::Colon) !== null ? $this->parseTypeDeclaration($cursor) : null;
        $body       = $this->parseBlockStatement($cursor);

        return new FunctionNode(name: $name, params: $params, returnType: $returnType, body: $body, returnsRef: $byRef, attributeGroups: $groups, nodeSpan: Span::merge($token->span, $body->span()));
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseClassLike(TokenCursor $cursor, array $groups): Node
    {
        $start      = $cursor->current();
        $isAbstract = false;
        $isFinal    = false;
        $isReadonly = false;

        while ($cursor->current()->isOneOf(TokenKind::KwAbstract, TokenKind::KwFinal, TokenKind::KwReadonly)) {
            match ($cursor->consume()->kind) {
                TokenKind::KwAbstract => $isAbstract = true,
                TokenKind::KwFinal    => $isFinal = true,
                default               => $isReadonly = true,
            };
        }

        $keyword = $cursor->current();

        if ($keyword->isOneOf(TokenKind::KwClass, TokenKind::KwInterface, TokenKind::KwTrait, TokenKind::KwEnum)) {
            $cursor->consume();
        } else {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected 'class', got '{$keyword->lexeme}'", span: $keyword->span);
            $keyword = new Token(kind: TokenKind::KwClass, lexeme: 'class', span: $keyword->span);
        }

        $nameToken = $cursor->current();
        $name      = '';

        if ($nameToken->isOneOf(TokenKind::Identifier, TokenKind::KwEnum)) {
            $name = $cursor->consume()->lexeme;
        } else {
            $cursor->expect(TokenKind::Identifier);
        }

        switch ($keyword->kind) {
            case TokenKind::KwInterface:
                $extends = $cursor->match(TokenKind::KwExtends) !== null ? $this->parseNameList($cursor) : [];
                $members = $this->parseClassBody($cursor);

                return new InterfaceNode(name: $name, extends: $extends, members: $members, attributeGroups: $groups, nodeSpan: Span::merge($start->span, $cursor->previous()->span));

            case TokenKind::KwTrait:
                $members = $this->parseClassBody($cursor);

                return new TraitNode(name: $name, members: $members, attributeGroups: $groups, nodeSpan: Span::merge($start->span, $cursor->previous()->span));

            case TokenKind::KwEnum:
                $scalar     = $cursor->match(TokenKind::Colon) !== null ? $this->parseTypeDeclaration($cursor) : null;
                $implements = $cursor->match(TokenKind::KwImplements) !== null ? $this->parseNameList($cursor) : [];
                $members    = $this->parseClassBody($cursor);

                return new EnumNode(name: $name, scalarType: $scalar, implements: $implements, members: $members, attributeGroups: $groups, nodeSpan: Span::merge($start->span, $cursor->previous()->span));

            default:
                $extends    = $cursor->match(TokenKind::KwExtends) !== null ? $this->expr->parseClassName($cursor) : null;
                $implements = $cursor->match(TokenKind::KwImplements) !== null ? $this->parseNameList($cursor) : [];
                $members    = $this->parseClassBody($cursor);

                return new ClassNode(
                    name: $name,
                    isAbstract: $isAbstract,
                    isFinal: $isFinal,
                    isReadonly: $isReadonly,
                    extends: $extends,
                    implements: $implements,
                    members: $members,
                    attributeGroups: $groups,
                    nodeSpan: Span::merge($start->span, $cursor->previous()->span),
                );
        }
    }

    /** @return list<Node> */
    private function parseNameList(TokenCursor $cursor): array
    {
        $names = [];

        do {
            $names[] = $this->expr->parseClassName($cursor);
        } while ($cursor->match(TokenKind::Comma) !== null);

        return $names;
    }

    // ── Class members ────────────────────────────────────────────────────

    /** @return list<Node> */
    private function parseClassMember(TokenCursor $cursor): array
    {
        $groups = $this->parseAttributeGroups($cursor);
        $start  = $cursor->current();

        if ($start->kind === TokenKind::Semicolon) {
            // Unlike statement lists, class bodies have no empty statement.
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Unexpected ';' in class body", span: $start->span);
            $cursor->consume();

            return [];
        }

        if ($start->kind === TokenKind::KwUse) {
            return [$this->parseTraitUse($cursor)];
        }

        if ($start->kind === TokenKind::KwCase) {
            return [$this->parseEnumCase($cursor, $groups)];
        }

        $before    = $cursor->position();
        $modifiers = $this->parseModifiers($cursor);

        // A property needs at least one modifier (public, var, static, readonly…).
        if ($cursor->position() === $before && !$cursor->check(TokenKind::KwConst) && !$cursor->check(TokenKind::KwFunction)) {
            $this->bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: "Expected a modifier (public, protected, private, var, static or readonly), got '{$start->lexeme}'", span: $start->span);
        }

        $nodes = match (true) {
            $cursor->check(TokenKind::KwConst)    => $this->parseClassConstants(cursor: $cursor, m: $modifiers, groups: $groups, start: $start),
            $cursor->check(TokenKind::KwFunction) => [$this->parseMethod(cursor: $cursor, m: $modifiers, groups: $groups, start: $start)],
            default                               => $this->parseProperties(cursor: $cursor, m: $modifiers, groups: $groups, start: $start),
        };

        // No visibility keyword → implicitly public. Recorded as metadata so
        // printers can round-trip the source (`const X`, `function f()`).
        if ($modifiers['visibility'] === null) {
            $nodes = array_map(static fn(Node $n): Node => $n->withAttribute('implicitVisibility', true), $nodes);
        }

        return $nodes;
    }

    /** @return Modifiers */
    private function parseModifiers(TokenCursor $cursor): array
    {
        $m = ['visibility' => null, 'write' => null, 'static' => false, 'abstract' => false, 'final' => false, 'readonly' => false];

        while (true) {
            $kind = $cursor->current()->kind;

            match ($kind) {
                TokenKind::KwPublic       => $m['visibility'] = Visibility::Public,
                TokenKind::KwProtected    => $m['visibility'] = Visibility::Protected,
                TokenKind::KwPrivate      => $m['visibility'] = Visibility::Private,
                TokenKind::KwPublicSet    => $m['write'] = Visibility::Public,
                TokenKind::KwProtectedSet => $m['write'] = Visibility::Protected,
                TokenKind::KwPrivateSet   => $m['write'] = Visibility::Private,
                TokenKind::KwStatic       => $m['static'] = true,
                TokenKind::KwAbstract     => $m['abstract'] = true,
                TokenKind::KwFinal        => $m['final'] = true,
                TokenKind::KwReadonly     => $m['readonly'] = true,
                TokenKind::KwVar          => null,
                default                   => null,
            };

            if (!$cursor->current()->isOneOf(
                TokenKind::KwPublic,
                TokenKind::KwProtected,
                TokenKind::KwPrivate,
                TokenKind::KwPublicSet,
                TokenKind::KwProtectedSet,
                TokenKind::KwPrivateSet,
                TokenKind::KwStatic,
                TokenKind::KwAbstract,
                TokenKind::KwFinal,
                TokenKind::KwReadonly,
                TokenKind::KwVar,
            )) {
                return $m;
            }

            $cursor->consume();
        }
    }

    /**
     * @param Modifiers                $m
     * @param list<AttributeGroupNode> $groups
     */
    private function parseMethod(TokenCursor $cursor, array $m, array $groups, Token $start): Node
    {
        $cursor->consume(); // function
        $byRef      = $cursor->match(TokenKind::Ampersand) !== null;
        $name       = $this->declaredName(cursor: $cursor, valid: ExpressionParser::isIdentifierLike($cursor->current()), what: 'method name'); // semi-reserved words allowed (PHP ≥ 7.0)
        $params     = $this->parseParameterList($cursor);
        $returnType = $cursor->match(TokenKind::Colon) !== null ? $this->parseTypeDeclaration($cursor) : null;
        $body       = null;

        if ($cursor->check(TokenKind::LeftBrace)) {
            $body = $this->parseBlockStatement($cursor);
        } else {
            $this->endStatement($cursor); // abstract or interface method
        }

        return new MethodNode(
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
            nodeSpan: Span::merge($start->span, $cursor->previous()->span),
        );
    }

    /**
     * @param Modifiers                $m
     * @param list<AttributeGroupNode> $groups
     *
     * @return list<Node>
     */
    private function parseClassConstants(TokenCursor $cursor, array $m, array $groups, Token $start): array
    {
        $cursor->consume(); // const

        // PHP 8.3 typed constants: a type precedes the name
        $type  = $cursor->peek(1)->kind !== TokenKind::Assign ? $this->parseTypeDeclaration($cursor) : null;
        $nodes = [];

        do {
            // Semi-reserved words are valid constant names, except `class`.
            $candidate = $cursor->current();
            $name      = $this->declaredName(cursor: $cursor, valid: ExpressionParser::isIdentifierLike($candidate) && $candidate->kind !== TokenKind::KwClass, what: 'constant name');
            $cursor->expect(TokenKind::Assign);
            $value   = $this->expr->parse($cursor);
            $nodes[] = new ClassConstantNode(
                visibility: $m['visibility'] ?? Visibility::Public,
                name: $name,
                value: $value,
                type: $type,
                isFinal: $m['final'],
                nodeSpan: Span::merge($start->span, $value->span()),
                attributeGroups: $groups,
            );
        } while ($cursor->match(TokenKind::Comma) !== null);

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
    private function parseProperties(TokenCursor $cursor, array $m, array $groups, Token $start): array
    {
        $type  = $cursor->check(TokenKind::Variable) ? null : $this->parseTypeDeclaration($cursor);
        $nodes = [];

        do {
            $var = $cursor->expect(TokenKind::Variable);

            if ($var->kind !== TokenKind::Variable) {
                return $nodes;
            }

            $default = $cursor->match(TokenKind::Assign) !== null ? $this->expr->parse($cursor) : null;
            $hooks   = $cursor->check(TokenKind::LeftBrace) ? $this->parsePropertyHooks($cursor) : [];
            $nodes[] = new PropertyNode(
                visibility: $m['visibility'] ?? Visibility::Public,
                writeVisibility: $m['write'],
                isReadonly: $m['readonly'],
                isStatic: $m['static'],
                type: $type,
                name: substr($var->lexeme, 1),
                default: $default,
                hooks: $hooks,
                attributeGroups: $groups,
                nodeSpan: Span::merge($start->span, $cursor->previous()->span),
                isAbstract: $m['abstract'],
                isFinal: $m['final'],
            );

            if ($hooks !== []) {
                return $nodes; // a hooked property ends at its closing brace
            }
        } while ($cursor->match(TokenKind::Comma) !== null);

        $this->endStatement($cursor);

        return $nodes;
    }

    /** @return list<PropertyHookNode> */
    private function parsePropertyHooks(TokenCursor $cursor): array
    {
        $cursor->consume(); // {
        $hooks = [];

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $before = $cursor->position();
            $hook   = $this->parsePropertyHook($cursor);

            if ($hook !== null) {
                $hooks[] = $hook;
            }

            if ($cursor->position() === $before) {
                $this->skipUnexpected($cursor);
            }
        }

        $cursor->expect(TokenKind::RightBrace);

        return $hooks;
    }

    /** SPEC-002 PropertyHook: [attrs] [final] [&] (get|set) [(param)] body */
    private function parsePropertyHook(TokenCursor $cursor): ?PropertyHookNode
    {
        $groups  = $this->parseAttributeGroups($cursor);
        $start   = $cursor->current();
        $isFinal = $cursor->match(TokenKind::KwFinal) !== null;
        $byRef   = $cursor->match(TokenKind::Ampersand) !== null;
        $word    = strtolower($cursor->current()->lexeme);

        if ($word !== 'get' && $word !== 'set') {
            $cursor->expect(TokenKind::KwGet);

            return null;
        }

        $cursor->consume();
        $kind  = $word === 'set' ? PropertyHookKind::Set : ($byRef ? PropertyHookKind::GetByRef : PropertyHookKind::Get);
        $param = null;

        if ($cursor->check(TokenKind::LeftParen)) {
            $param = $this->parseParameterList($cursor)[0] ?? null;
        }

        $isShort = false;
        $body    = null;

        if ($cursor->match(TokenKind::DoubleArrow) !== null) {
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
        $span = self::spanIncludingChildren(Span::merge($start->span, $cursor->previous()->span), [...$groups, $param, $body]);

        $hook = new PropertyHookNode(hookKind: $kind, isFinal: $isFinal, isAbstract: $body === null, isShort: $isShort, param: $param, body: $body, nodeSpan: $span);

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
        $groups = $this->parseAttributeGroups($cursor);
        $start  = $cursor->current();
        $m      = $this->parseModifiers($cursor); // constructor promotion
        $type   = $cursor->current()->isOneOf(TokenKind::Variable, TokenKind::Ampersand, TokenKind::Ellipsis)
            ? null
            : $this->parseTypeDeclaration($cursor);

        $byRef    = $cursor->match(TokenKind::Ampersand) !== null;
        $variadic = $cursor->match(TokenKind::Ellipsis) !== null;
        $var      = $cursor->expect(TokenKind::Variable);
        $name     = $var->kind === TokenKind::Variable ? substr($var->lexeme, 1) : '';
        $default  = $cursor->match(TokenKind::Assign) !== null ? $this->expr->parse($cursor) : null;
        $hooks    = $cursor->check(TokenKind::LeftBrace) ? $this->parsePropertyHooks($cursor) : [];

        return new ParamNode(
            type: $type,
            name: $name,
            default: $default,
            variadic: $variadic,
            byRef: $byRef,
            visibility: $m['visibility'],
            isReadonly: $m['readonly'],
            hooks: $hooks,
            nodeSpan: Span::merge($start->span, $cursor->previous()->span),
            writeVisibility: $m['write'],
            attributeGroups: $groups,
            isFinal: $m['final'],
        );
    }

    private function parseTraitUse(TokenCursor $cursor): Node
    {
        $token       = $cursor->consume();
        $traits      = $this->parseNameList($cursor);
        $adaptations = [];

        if ($cursor->match(TokenKind::LeftBrace) !== null) {
            while (!$cursor->isAtEnd() && !$cursor->check(TokenKind::RightBrace)) {
                $before        = $cursor->position();
                $adaptations[] = $this->parseTraitAdaptation($cursor);

                if ($cursor->position() === $before) {
                    $cursor->consume();
                }
            }

            $cursor->expect(TokenKind::RightBrace);
        } else {
            $this->endStatement($cursor);
        }

        return new TraitUseNode(traits: $traits, adaptations: $adaptations, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    /** `T::m insteadof U, V;` or `[T::]m as [visibility|final] [alias];` */
    private function parseTraitAdaptation(TokenCursor $cursor): Node
    {
        $start = $cursor->current();
        $trait = null;

        if ($cursor->peek(1)->kind === TokenKind::DoubleColon) {
            $trait = $this->expr->parseClassName($cursor);
            $cursor->consume();
        }

        $method = $this->declaredName(cursor: $cursor, valid: ExpressionParser::isIdentifierLike($cursor->current()), what: 'method name');

        if ($trait !== null && $cursor->match(TokenKind::KwInsteadof) !== null) {
            $insteadof = $this->parseNameList($cursor);
            $this->endStatement($cursor);

            return new TraitPrecedenceNode(trait: $trait, method: $method, insteadof: $insteadof, nodeSpan: Span::merge($start->span, $cursor->previous()->span));
        }

        $cursor->expect(TokenKind::KwAs);
        $visibility = self::visibilityOf($cursor->current());

        if ($visibility !== null) {
            $cursor->consume();
        }

        $final = $visibility === null && $cursor->match(TokenKind::KwFinal) !== null;
        $alias = $cursor->check(TokenKind::Semicolon) ? null : $this->declaredName(cursor: $cursor, valid: ExpressionParser::isIdentifierLike($cursor->current()), what: 'alias');
        $this->endStatement($cursor);

        return new TraitAliasNode(
            trait: $trait,
            method: $method,
            visibility: $visibility,
            isFinal: $final,
            alias: $alias,
            nodeSpan: Span::merge($start->span, $cursor->previous()->span),
        );
    }

    private static function visibilityOf(Token $token): ?Visibility
    {
        return match ($token->kind) {
            TokenKind::KwPublic    => Visibility::Public,
            TokenKind::KwProtected => Visibility::Protected,
            TokenKind::KwPrivate   => Visibility::Private,
            default                => null,
        };
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseEnumCase(TokenCursor $cursor, array $groups): Node
    {
        $token = $cursor->consume();
        $name  = $cursor->consume()->lexeme;
        $value = $cursor->match(TokenKind::Assign) !== null ? $this->expr->parse($cursor) : null;
        $this->endStatement($cursor);

        return new EnumCaseNode(name: $name, value: $value, attributeGroups: $groups, nodeSpan: Span::merge($token->span, $cursor->previous()->span));
    }

    // ── Types ────────────────────────────────────────────────────────────

    private function parseIntersectionType(TokenCursor $cursor): Node
    {
        $start = $cursor->current();
        $parts = [$this->parseTypeAtom($cursor)];

        // `A&B $x` is an intersection; `A &$x` is a by-reference parameter
        while ($cursor->check(TokenKind::Ampersand)
            && !$cursor->peek(1)->isOneOf(TokenKind::Variable, TokenKind::Ellipsis)) {
            $cursor->consume();
            $parts[] = $this->parseTypeAtom($cursor);
        }

        if (\count($parts) === 1) {
            return $parts[0];
        }

        $text = implode('&', array_map(self::typeText(...), $parts));

        return new TypeNode(name: $text, isNullable: false, isUnion: false, isIntersection: true, parts: $parts, nodeSpan: Span::merge($start->span, $parts[\count($parts) - 1]->span()));
    }

    private function parseTypeAtom(TokenCursor $cursor): Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget();
        $budget?->enter($cursor->previous()->span);
        ++$this->depth;

        try {
            $node = $this->parseTypeAtomAt($cursor);
            $cursor->budget()?->observe($node);

            return $node;
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseTypeAtomAt(TokenCursor $cursor): Node
    {
        $token = $cursor->current();

        if ($token->kind === TokenKind::LeftParen) {
            // DNF group (PHP 8.2): (A&B)|null
            $cursor->consume();
            $inner = $this->parseIntersectionType($cursor);
            $cursor->expect(TokenKind::RightParen);

            return $inner->withAttribute('parenthesized', true);
        }

        if (ExpressionParser::isTypeToken($token)) {
            $cursor->consume();

            return new TypeNode(name: $token->lexeme, isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: $token->span);
        }

        $cursor->expect(TokenKind::Identifier);

        return new ErrorNode(nodeSpan: $token->span, message: "Expected type, got '{$token->lexeme}'", code: DiagnosticCode::UNEXPECTED_TOKEN, expected: []);
    }

    private static function typeText(Node $type): string
    {
        if (!$type instanceof TypeNode) {
            return '?';
        }

        $text = ($type->isNullable() ? '?' : '') . $type->name();

        return $type->attribute('parenthesized') === true ? "({$text})" : $text;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function parseDiscardableExpression(TokenCursor $cursor): Node
    {
        $cast = $cursor->match(TokenKind::CastVoid);
        $operand = $this->expr->parse($cursor);

        if ($cast === null) {
            return $operand;
        }

        $node = new CastNode(castKind: TokenKind::CastVoid, operand: $operand, nodeSpan: Span::merge($cast->span, $operand->span()));
        $cursor->budget()?->observe($node);

        return $node;
    }

    /** @return list<Node> */
    private function parseExpressionList(TokenCursor $cursor, TokenKind $end, bool $allowVoid = false): array
    {
        $items = [];

        while (!$cursor->check($end) && !$cursor->isAtEnd()) {
            $items[] = $allowVoid ? $this->parseDiscardableExpression($cursor) : $this->expr->parse($cursor);

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }
        }

        return $items;
    }

    private function atStatementEnd(TokenCursor $cursor): bool
    {
        return $cursor->current()->isOneOf(TokenKind::Semicolon, TokenKind::CloseTag, TokenKind::Eof);
    }

    private function skipTag(TokenCursor $cursor): null
    {
        $cursor->consume();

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
        return ((float) hrtime(true) - (float) $start) / 1e6;
    }
}
