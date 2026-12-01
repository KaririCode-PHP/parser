<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser\Pratt;

use KaririCode\Parser\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\AST\Decl\ClassNode;
use KaririCode\Parser\AST\ErrorNode;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\OperatorAssociativity;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Parser\StatementContext;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use KaririCode\Parser\Parser\Recovery\ErrorRecovery;

// ── Expression Parser — Pratt TDOP ───────────────────────────────────
//
// ADR-001. One loop, one integer comparison per token; every construct
// is a named method (ADR-006 GAP-10). Grammar rules a plain binding-power
// table gets wrong are handled explicitly and verified against
// nikic/php-parser (tests/Integration/PrecedenceConformanceTest):
//   - `variable '=' expr` binds whatever sits to its left: `!$a = 1` is
//     `!($a = 1)` (zend_language_parser.y, rule for assignment).
//   - Non-associative comparison chains (`1 < 2 > 1`) are diagnosed.
//   - Unparenthesised nested ternaries are diagnosed (PHP 8 fatal).
// Closures, attributes and anonymous classes need statement rules; they
// are delegated through StatementContext.

/**
 * Parses PHP expressions with one Pratt (top-down operator precedence)
 * loop and a named method per construct, and diagnoses the shapes PHP 8
 * rejects: unparenthesised nested ternaries and chained non-associative
 * comparisons.
 *
 * Preconditions: closures, arrow functions, attributes and anonymous classes
 * need a StatementContext; without one they fail with
 * ConfigurationException (PS_9990).
 *
 * Thread-safety: keeps the nesting of the array literal being parsed; one
 * parse at a time.
 *
 * Side effects: advances the cursor; reports diagnostics to the cursor's
 * bag.
 *
 * Example:
 *
 *     $cursor = (new PhpLexer())->stream('<?php $a + $b * 2;', new DiagnosticBag());
 *     $cursor->consume();
 *     $sum = (new ExpressionParser())->parse($cursor);
 *
 * References: ADR-001, ADR-006; tests/Integration/PrecedenceConformanceTest
 * (nikic/php-parser as oracle). ARFA 1.3 P1: nodes built once, never
 * mutated.
 */
final class ExpressionParser
{
    private const int CASCADE_WINDOW = 10;

    private const string LABEL = '/\A[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/';

    private readonly StringInterpolation $interpolation;

    /** Nesting of array/list literals being parsed (destructuring check). */
    private int $arrayDepth = 0;

    /** True while parsing a foreach target, where `[, $b]` is legal. */
    private bool $allowHoles = false;

    /** Expressions entered and not yet left (ErrorRecovery::MAX_DEPTH). */
    private int $depth = 0;

    public function __construct(
        private readonly ?StatementContext $context = null,
    ) {
        $this->interpolation = new StringInterpolation($this);
    }

    public function parse(TokenCursor $cursor, int $minBp = 0): Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget();
        $budget?->enter($cursor->previous()->span);
        ++$this->depth;

        try {
            $node = $this->parseAt($cursor, $minBp);
            $cursor->budget()?->observe($node);

            return $node;
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseAt(TokenCursor $cursor, int $minBp): Node
    {
        $current = $cursor->current();

        if (self::isTerminator($current->kind)) {
            return $this->missingOperand($cursor, $current);
        }

        if ($current->kind === TokenKind::AttributeStart) {
            $groups = $this->context()->parseAttributeGroups($cursor);
            $left   = $this->nud($cursor->consume(), $cursor)->withAttribute('attributeGroups', $groups);
        } else {
            $left = $this->nud($cursor->consume(), $cursor);
        }

        $cursor->budget()?->observe($left);

        // `[, $b]` is only legal as a destructuring target (PHP: "Cannot use
        // empty array elements in arrays"). The outermost literal decides.
        if ($left instanceof Expr\ArrayLiteralNode && $this->arrayDepth === 0 && !$this->allowHoles
            && $cursor->current()->kind !== TokenKind::Assign && self::hasHoles($left)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::EMPTY_ARRAY_ELEMENT, message: 'Cannot use empty array elements in arrays', span: $left->span());
        }

        return $this->parseInfix(cursor: $cursor, left: $left, minBp: $minBp);
    }

    private function parseInfix(TokenCursor $cursor, Node $left, int $minBp): Node
    {
        while (true) {
            $kind = $cursor->current()->kind;

            // A token without an infix binding is never an operator, even
            // when the caller supplies a negative minimum binding power.
            $power = BindingPower::left($kind);
            if ($power === 0) {
                break;
            }

            if ($power <= $minBp
                && !(BindingPower::isAssignment($kind) && self::isAssignable($left))) {
                break;
            }

            $left = $this->led(token: $cursor->consume(), left: $left, cursor: $cursor);
            $cursor->budget()?->observe($left);
        }

        return $left;
    }

    /**
     * Arguments after an already consumed "(" — the caller expects ")".
     *
     * @return list<Node>
     */
    public function parseArgumentList(TokenCursor $cursor, bool $allowPartial = false): array
    {
        // First-class callable syntax `f(...)` — PHP 8.1
        // Ref: wiki.php.net/rfc/first_class_callable_syntax
        if ($cursor->check(TokenKind::Ellipsis) && $cursor->peek(1)->kind === TokenKind::RightParen) {
            return [new Expr\VariadicPlaceholderNode($cursor->consume()->span)];
        }

        $args = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $args[] = $this->parseArgument($cursor, $allowPartial);

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }
        }

        return self::markCallableTrailingComma($args, $cursor);
    }

    /**
     * @param list<Node> $args
     * @return list<Node>
     */
    private static function markCallableTrailingComma(array $args, TokenCursor $cursor): array
    {
        if (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode && $cursor->previous()->kind === TokenKind::Comma) {
            $args[0] = $args[0]->withAttribute('trailingComma', true);
        }

        return $args;
    }

    /** A class/interface/trait name (identifier-like or qualified). */
    public function parseName(TokenCursor $cursor): Node
    {
        $token = $cursor->current();

        if (self::isNameToken($token)) {
            $cursor->consume();

            return new Expr\NameNode($token->lexeme, $token->span);
        }

        return $this->missingOperand(cursor: $cursor, token: $token, what: 'name');
    }

    /** Parses a foreach key/value target, where `[, $b]` is legal. */
    public function parseTarget(TokenCursor $cursor): Node
    {
        $previous         = $this->allowHoles;
        $this->allowHoles = true;

        try {
            return $this->parse($cursor);
        } finally {
            $this->allowHoles = $previous;
        }
    }

    /** Class, interface, trait, attribute or caught-exception name. */
    public function parseClassName(TokenCursor $cursor): Node
    {
        $token = $cursor->current();

        if (self::isClassNameToken($token)) {
            $cursor->consume();

            return new Expr\NameNode($token->lexeme, $token->span);
        }

        return $this->missingOperand(cursor: $cursor, token: $token, what: 'class name');
    }

    /** Reserved words are not class names (`enum` is contextual). */
    public static function isClassNameToken(Token $token): bool
    {
        return $token->isOneOf(TokenKind::Identifier, TokenKind::QualifiedName, TokenKind::FullyQualifiedName, TokenKind::RelativeName, TokenKind::KwEnum);
    }

    /** PHP reserves the scalar type names for classes only, not functions. */
    public static function isFunctionNameToken(Token $token): bool
    {
        return $token->isOneOf(
            TokenKind::Identifier,
            TokenKind::KwEnum,
            TokenKind::KwReadonly,
            TokenKind::KwBool,
            TokenKind::KwInt,
            TokenKind::KwFloat,
            TokenKind::KwString,
            TokenKind::KwVoid,
            TokenKind::KwNever,
            TokenKind::KwMixed,
            TokenKind::KwIterable,
            TokenKind::KwObject,
        );
    }

    public static function isTypeToken(Token $token): bool
    {
        return self::isClassNameToken($token) || $token->isOneOf(
            TokenKind::KwArray,
            TokenKind::KwCallable,
            TokenKind::KwStatic,
            TokenKind::KwSelf,
            TokenKind::KwParent,
            TokenKind::KwBool,
            TokenKind::KwInt,
            TokenKind::KwFloat,
            TokenKind::KwString,
            TokenKind::KwVoid,
            TokenKind::KwNever,
            TokenKind::KwNull,
            TokenKind::KwTrue,
            TokenKind::KwFalse,
            TokenKind::KwMixed,
            TokenKind::KwIterable,
            TokenKind::KwObject,
        );
    }

    private static function hasHoles(Expr\ArrayLiteralNode $array): bool
    {
        foreach ($array->items() as $item) {
            if ($item === null || ($item->value() instanceof Expr\ArrayLiteralNode && self::hasHoles($item->value()))) {
                return true;
            }
        }

        return false;
    }

    public static function isIdentifierLike(Token $token): bool
    {
        return preg_match(self::LABEL, $token->lexeme) === 1;
    }

    public static function isNameToken(Token $token): bool
    {
        return $token->isOneOf(TokenKind::QualifiedName, TokenKind::FullyQualifiedName, TokenKind::RelativeName)
            || self::isIdentifierLike($token);
    }

    // ── Prefix dispatch (nud) ────────────────────────────────────────────

    private function nud(Token $token, TokenCursor $cursor): Node
    {
        return match ($token->kind) {
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString
                => $this->interpolation->parse(token: $token, bag: $cursor->bag(), budget: $cursor->budget())
                    ?? new Expr\LiteralNode(literalKind: $token->kind, value: $token->lexeme, nodeSpan: $token->span),

            TokenKind::LiteralInteger, TokenKind::LiteralFloat,
            TokenKind::KwTrue, TokenKind::KwFalse, TokenKind::KwNull,
            TokenKind::MagicClass, TokenKind::MagicDir, TokenKind::MagicFile, TokenKind::MagicFunction,
            TokenKind::MagicLine, TokenKind::MagicMethod, TokenKind::MagicNamespace, TokenKind::MagicTrait,
            TokenKind::MagicProperty
                => new Expr\LiteralNode(literalKind: $token->kind, value: $token->lexeme, nodeSpan: $token->span),

            TokenKind::Variable => $this->parseVariable($token, $cursor),

            // Semi-reserved words behave as names in expression position
            TokenKind::Identifier, TokenKind::QualifiedName, TokenKind::FullyQualifiedName,
            TokenKind::RelativeName, TokenKind::KwSelf, TokenKind::KwParent, TokenKind::KwBool,
            TokenKind::KwInt, TokenKind::KwFloat, TokenKind::KwString, TokenKind::KwVoid,
            TokenKind::KwNever, TokenKind::KwMixed, TokenKind::KwIterable, TokenKind::KwObject,
            TokenKind::KwEnum, TokenKind::KwReadonly
                => new Expr\NameNode($token->lexeme, $token->span),

            TokenKind::KwStatic => $this->parseStaticPrefix($token, $cursor),

            TokenKind::BoolNot => $this->parseUnary(token: $token, cursor: $cursor, bp: BindingPower::PREFIX_NOT),

            TokenKind::Minus, TokenKind::Plus, TokenKind::Tilde, TokenKind::At,
            TokenKind::Ampersand, TokenKind::Increment, TokenKind::Decrement
                => $this->parseUnary(token: $token, cursor: $cursor, bp: BindingPower::PREFIX_UNARY),

            TokenKind::CastInt, TokenKind::CastFloat, TokenKind::CastString, TokenKind::CastBool,
            TokenKind::CastArray, TokenKind::CastObject, TokenKind::CastUnset
                => $this->parseCast($token, $cursor),

            TokenKind::LeftParen   => $this->parseGrouping($cursor),
            TokenKind::LeftBracket => $this->parseArrayLiteral(open: $token, cursor: $cursor, close: TokenKind::RightBracket, long: false),
            TokenKind::KwArray     => $this->parseLongArray($token, $cursor),
            TokenKind::KwList      => $this->parseList($token, $cursor),
            TokenKind::KwIsset     => $this->parseIsset($token, $cursor),
            TokenKind::KwEmpty     => $this->parseEmpty($token, $cursor),
            TokenKind::KwEval      => $this->parseEval($token, $cursor),
            TokenKind::KwExit      => $this->parseExit($token, $cursor),
            TokenKind::KwPrint     => $this->parsePrint($token, $cursor),
            TokenKind::KwInclude, TokenKind::KwIncludeOnce, TokenKind::KwRequire, TokenKind::KwRequireOnce
                => $this->parseInclude($token, $cursor),
            TokenKind::KwClone     => $this->parseClone($token, $cursor),
            TokenKind::KwThrow     => $this->parseUnary(token: $token, cursor: $cursor, bp: 0),
            TokenKind::KwNew       => $this->parseNew($token, $cursor),
            TokenKind::KwYield     => $this->parseYield($token, $cursor),
            TokenKind::KwYieldFrom => $this->parseYieldFrom($token, $cursor),
            TokenKind::KwFunction  => $this->parseClosure(cursor: $cursor, isStatic: false, start: $token->span),
            TokenKind::KwFn        => $this->parseArrowFunction(cursor: $cursor, isStatic: false, start: $token->span),
            TokenKind::KwMatch     => $this->parseMatch($token, $cursor),

            default => $this->unexpected($token, $cursor),
        };
    }

    // ── Infix dispatch (led) ─────────────────────────────────────────────

    private function led(Token $token, Node $left, TokenCursor $cursor): Node
    {
        return match ($token->kind) {
            TokenKind::PipeForward   => $this->parsePipe(token: $token, left: $left, cursor: $cursor),
            TokenKind::Coalesce      => $this->parseCoalesce(token: $token, left: $left, cursor: $cursor),
            TokenKind::Question      => $this->parseTernary(token: $token, left: $left, cursor: $cursor),
            TokenKind::LeftParen     => $this->parseCall($left, $cursor),
            TokenKind::LeftBracket   => $this->parseSubscript($left, $cursor),
            TokenKind::Arrow,
            TokenKind::NullsafeArrow => $this->parseMemberAccess(token: $token, left: $left, cursor: $cursor),
            TokenKind::DoubleColon   => $this->parseStaticAccess($left, $cursor),
            TokenKind::Increment,
            TokenKind::Decrement     => new Expr\UnaryNode(operator: $token->kind, operand: $left, prefix: false, nodeSpan: Span::merge($left->span(), $token->span)),
            default                  => BindingPower::isAssignment($token->kind)
                ? $this->parseAssignment(token: $token, left: $left, cursor: $cursor)
                : $this->parseBinary(token: $token, left: $left, cursor: $cursor),
        };
    }

    // ── Prefix sub-parsers ───────────────────────────────────────────────

    private function parseVariable(Token $token, TokenCursor $cursor): Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget();
        $budget?->enter($cursor->previous()->span);
        ++$this->depth;

        try {
            return $this->parseVariableAt($token, $cursor);
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseVariableAt(Token $token, TokenCursor $cursor): Node
    {
        if ($token->lexeme !== '$') {
            return new Expr\VariableNode($token->lexeme, $token->span);
        }

        // Variable variables: $$name and braced name expressions.
        if ($cursor->check(TokenKind::Variable)) {
            $inner = $this->parseVariable($cursor->consume(), $cursor);
            if ($inner instanceof ErrorNode) {
                return $inner;
            }

            $span = Span::merge($token->span, $inner->span());

            if ($inner instanceof Expr\VariableNode && $inner->nameExpression() === null) {
                return new Expr\VariableNode('$' . $inner->name(), $span);
            }

            return new Expr\VariableNode(name: '${…}', nodeSpan: $span, nameExpression: $inner);
        }

        if ($cursor->check(TokenKind::LeftBrace)) {
            $cursor->consume();
            $inner = $this->parse($cursor);
            $close = $cursor->expect(TokenKind::RightBrace);

            return new Expr\VariableNode(name: '${…}', nodeSpan: Span::merge($token->span, $close->span), nameExpression: $inner);
        }

        return $this->unexpected($token, $cursor);
    }

    private function parseStaticPrefix(Token $token, TokenCursor $cursor): Node
    {
        if ($cursor->match(TokenKind::KwFunction) !== null) {
            return $this->parseClosure(cursor: $cursor, isStatic: true, start: $token->span);
        }

        if ($cursor->match(TokenKind::KwFn) !== null) {
            return $this->parseArrowFunction(cursor: $cursor, isStatic: true, start: $token->span);
        }

        return new Expr\NameNode($token->lexeme, $token->span);
    }

    private function parseUnary(Token $token, TokenCursor $cursor, int $bp): Node
    {
        $operand = $this->parse($cursor, $bp);

        return new Expr\UnaryNode(operator: $token->kind, operand: $operand, prefix: true, nodeSpan: Span::merge($token->span, $operand->span()));
    }

    private function parseClone(Token $token, TokenCursor $cursor): Node
    {
        if ($cursor->match(TokenKind::LeftParen) === null) {
            return $this->parseUnary(token: $token, cursor: $cursor, bp: BindingPower::PREFIX_CLONE);
        }

        $args = $this->parseArgumentList($cursor);
        $trailingComma = $cursor->previous()->kind === TokenKind::Comma;
        $close = $cursor->expect(TokenKind::RightParen);

        if (count($args) === 1 && !$trailingComma && self::isCloneOperand($args[0])) {
            $group = $args[0]->withAttribute('parenthesized', true);
            $cursor->budget()?->observe($group);
            $operand = $this->parseInfix(cursor: $cursor, left: $group, minBp: BindingPower::PREFIX_CLONE);

            return new Expr\UnaryNode(operator: $token->kind, operand: $operand, prefix: true, nodeSpan: Span::merge($token->span, $operand->span()));
        }

        $callee = (new Expr\NameNode($token->lexeme, $token->span))->withAttribute('intrinsicGlobal', true);
        $call = new Expr\FunctionCallNode(callee: $callee, arguments: $args, nodeSpan: Span::merge($token->span, $close->span));

        return $trailingComma ? $call->withAttribute('trailingComma', true) : $call;
    }

    private static function isCloneOperand(Node $node): bool
    {
        return !$node instanceof Expr\NamedArgumentNode
            && !$node instanceof Expr\SpreadNode
            && !$node instanceof Expr\VariadicPlaceholderNode;
    }

    private function parseCast(Token $token, TokenCursor $cursor): Node
    {
        $operand = $this->parse($cursor, BindingPower::PREFIX_UNARY);

        return new Expr\CastNode(castKind: $token->kind, operand: $operand, nodeSpan: Span::merge($token->span, $operand->span()));
    }

    private function parseGrouping(TokenCursor $cursor): Node
    {
        $inner = $this->parse($cursor);
        $cursor->expect(TokenKind::RightParen);

        return $inner->withAttribute('parenthesized', true);
    }

    private function parseLongArray(Token $token, TokenCursor $cursor): Node
    {
        if ($cursor->match(TokenKind::LeftParen) === null) {
            return $this->unexpected($token, $cursor);
        }

        return $this->parseArrayLiteral(open: $token, cursor: $cursor, close: TokenKind::RightParen, long: true);
    }

    private function parseArrayLiteral(Token $open, TokenCursor $cursor, TokenKind $close, bool $long): Node
    {
        $items = $this->parseArrayItems($cursor, $close);
        $end   = $cursor->expect($close);

        return new Expr\ArrayLiteralNode(items: $items, nodeSpan: Span::merge($open->span, $end->span), longSyntax: $long);
    }

    private function parseList(Token $token, TokenCursor $cursor): Node
    {
        $cursor->expect(TokenKind::LeftParen);
        $items = $this->parseArrayItems($cursor, TokenKind::RightParen);
        $close = $cursor->expect(TokenKind::RightParen);

        return new Expr\ListNode($items, Span::merge($token->span, $close->span));
    }

    /** @return list<Expr\ArrayItemNode|null> null = skipped slot (`[, $b]`) */
    private function parseArrayItems(TokenCursor $cursor, TokenKind $close): array
    {
        ++$this->arrayDepth;

        try {
            $items = [];

            while (!$cursor->check($close) && !$cursor->isAtEnd()) {
                if ($cursor->check(TokenKind::Comma)) {
                    $items[] = null;
                    $cursor->consume();

                    continue;
                }

                $items[] = $this->parseArrayItem($cursor);

                if ($cursor->match(TokenKind::Comma) === null) {
                    break;
                }
            }

            return $items;
        } finally {
            --$this->arrayDepth;
        }
    }

    private function parseArrayItem(TokenCursor $cursor): Expr\ArrayItemNode
    {
        $start = $cursor->current();

        if ($cursor->match(TokenKind::Ellipsis) !== null) {
            $value = $this->parse($cursor);

            return new Expr\ArrayItemNode(key: null, value: $value, unpack: true, nodeSpan: Span::merge($start->span, $value->span()));
        }

        $value = $this->parse($cursor);
        $key   = null;

        if ($cursor->match(TokenKind::DoubleArrow) !== null) {
            $key   = $value;
            $value = $this->parse($cursor);
        }

        return new Expr\ArrayItemNode(key: $key, value: $value, unpack: false, nodeSpan: Span::merge($start->span, $value->span()));
    }

    private function parseIsset(Token $token, TokenCursor $cursor): Node
    {
        $cursor->expect(TokenKind::LeftParen);
        $vars = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $vars[] = $this->parse($cursor);

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }
        }

        $close = $cursor->expect(TokenKind::RightParen);

        return new Expr\IssetNode($vars, Span::merge($token->span, $close->span));
    }

    private function parseEmpty(Token $token, TokenCursor $cursor): Expr\EmptyNode
    {
        [$operand, $span] = $this->parseParenthesizedOperand($token, $cursor);

        return new Expr\EmptyNode($operand, $span);
    }

    private function parseEval(Token $token, TokenCursor $cursor): Expr\EvalNode
    {
        [$operand, $span] = $this->parseParenthesizedOperand($token, $cursor);

        return new Expr\EvalNode($operand, $span);
    }

    /** @return array{0: Node, 1: Span} operand and full span for `kw(expr)` */
    private function parseParenthesizedOperand(Token $token, TokenCursor $cursor): array
    {
        $cursor->expect(TokenKind::LeftParen);
        $operand = $this->parse($cursor);
        $close   = $cursor->expect(TokenKind::RightParen);

        return [$operand, Span::merge($token->span, $close->span)];
    }

    private function parseExit(Token $token, TokenCursor $cursor): Node
    {
        if ($cursor->match(TokenKind::LeftParen) === null) {
            return new Expr\ExitNode(null, $token->span);
        }

        $operand = $cursor->check(TokenKind::RightParen) ? null : $this->parse($cursor);
        $close   = $cursor->expect(TokenKind::RightParen);

        return new Expr\ExitNode($operand, Span::merge($token->span, $close->span));
    }

    private function parsePrint(Token $token, TokenCursor $cursor): Node
    {
        $operand = $this->parse($cursor, BindingPower::PRINT);

        return new Expr\PrintNode($operand, Span::merge($token->span, $operand->span()));
    }

    private function parseInclude(Token $token, TokenCursor $cursor): Node
    {
        // T_INCLUDE sits below `or`: `include 'a' or die()` includes ('a' or die())
        $operand = $this->parse($cursor, BindingPower::INCLUDE);

        return new Expr\IncludeNode(includeKind: $token->kind, expression: $operand, nodeSpan: Span::merge($token->span, $operand->span()));
    }

    private function parseYield(Token $token, TokenCursor $cursor): Node
    {
        if (self::isTerminator($cursor->current()->kind)) {
            return new Expr\YieldNode(key: null, value: null, isFrom: false, nodeSpan: $token->span);
        }

        $value = $this->parse($cursor, BindingPower::YIELD);
        $key   = null;

        if ($cursor->match(TokenKind::DoubleArrow) !== null) {
            $key   = $value;
            $value = $this->parse($cursor, BindingPower::YIELD);
        }

        return new Expr\YieldNode(key: $key, value: $value, isFrom: false, nodeSpan: Span::merge($token->span, $value->span()));
    }

    private function parseYieldFrom(Token $token, TokenCursor $cursor): Node
    {
        $value = $this->parse($cursor, BindingPower::YIELD);

        return new Expr\YieldNode(key: null, value: $value, isFrom: true, nodeSpan: Span::merge($token->span, $value->span()));
    }

    private function parseNew(Token $token, TokenCursor $cursor): Node
    {
        $groups = $cursor->check(TokenKind::AttributeStart) ? $this->context()->parseAttributeGroups($cursor) : [];

        if ($cursor->check(TokenKind::KwClass)
            || ($cursor->check(TokenKind::KwReadonly) && $cursor->peek(1)->kind === TokenKind::KwClass)) {
            return $this->parseAnonymousClass(new: $token, cursor: $cursor, groups: $groups);
        }

        $class = $this->parseClassReference($cursor);
        $args  = [];
        $end   = $class->span();

        if ($cursor->match(TokenKind::LeftParen) !== null) {
            $args = $this->parseArgumentList($cursor);
            $end  = $cursor->expect(TokenKind::RightParen)->span;
        }

        return new Expr\NewNode(class_: $class, arguments: $args, nodeSpan: Span::merge($token->span, $end));
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseAnonymousClass(Token $new, TokenCursor $cursor, array $groups): Node
    {
        $isReadonly = $cursor->match(TokenKind::KwReadonly) !== null;
        $cursor->expect(TokenKind::KwClass);

        $args = [];

        if ($cursor->match(TokenKind::LeftParen) !== null) {
            $args = $this->parseArgumentList($cursor);
            $cursor->expect(TokenKind::RightParen);
        }

        $extends = $cursor->match(TokenKind::KwExtends) !== null ? $this->parseClassName($cursor) : null;
        $implements = [];

        if ($cursor->match(TokenKind::KwImplements) !== null) {
            do {
                $implements[] = $this->parseClassName($cursor);
            } while ($cursor->match(TokenKind::Comma) !== null);
        }

        $members = $this->context()->parseClassBody($cursor);
        $span    = Span::merge($new->span, $cursor->previous()->span);
        $class   = new ClassNode(name: '', isAbstract: false, isFinal: false, isReadonly: $isReadonly, extends: $extends, implements: $implements, members: $members, attributeGroups: $groups, nodeSpan: $span);

        return new Expr\NewNode(class_: $class, arguments: $args, nodeSpan: $span);
    }

    /**
     * `new` operand: a class name, `(expr)`, or a variable with property,
     * array and static-property fetches — never a call (Zend: new_variable).
     */
    private function parseClassReference(TokenCursor $cursor): Node
    {
        $token = $cursor->current();

        if ($token->kind === TokenKind::LeftParen) {
            $cursor->consume();
            $expr = $this->parse($cursor);
            $cursor->expect(TokenKind::RightParen);

            return $expr;
        }

        if ($token->kind === TokenKind::Variable) {
            $ref = $this->parseVariable($cursor->consume(), $cursor);
        } elseif (self::isNameToken($token)) {
            $ref = new Expr\NameNode($cursor->consume()->lexeme, $token->span);
        } else {
            return $this->missingOperand(cursor: $cursor, token: $token, what: 'class name');
        }

        while (true) {
            $next = $cursor->current();

            if ($next->isOneOf(TokenKind::Arrow, TokenKind::NullsafeArrow)) {
                $cursor->consume();
                [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor);
                $ref = new Expr\PropertyAccessNode(object: $ref, property: $name, nullSafe: $next->kind === TokenKind::NullsafeArrow, nodeSpan: Span::merge($ref->span(), $nameSpan), nameExpression: $nameExpr);
            } elseif ($next->kind === TokenKind::LeftBracket) {
                $cursor->consume();
                $index = $cursor->check(TokenKind::RightBracket) ? null : $this->parse($cursor);
                $ref   = new Expr\ArrayAccessNode(array: $ref, index: $index, nodeSpan: Span::merge($ref->span(), $cursor->expect(TokenKind::RightBracket)->span));
            } elseif ($next->kind === TokenKind::DoubleColon && $cursor->peek(1)->kind === TokenKind::Variable) {
                $cursor->consume();
                $var = $cursor->consume();
                $ref = new Expr\ClassConstAccessNode(class_: $ref, member: $var->lexeme, nodeSpan: Span::merge($ref->span(), $var->span));
            } else {
                return $ref;
            }

            // Bound each intermediate reference before scanning another suffix.
            $cursor->budget()?->observe($ref);
        }
    }

    private function parseClosure(TokenCursor $cursor, bool $isStatic, Span $start): Node
    {
        $byRef  = $cursor->match(TokenKind::Ampersand) !== null;
        $params = $this->context()->parseParameterList($cursor);
        $uses   = [];

        if ($cursor->match(TokenKind::KwUse) !== null) {
            $cursor->expect(TokenKind::LeftParen);

            while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
                $amp = $cursor->match(TokenKind::Ampersand);
                $var = $cursor->expect(TokenKind::Variable);

                if ($var->kind === TokenKind::Variable) {
                    $node   = new Expr\VariableNode($var->lexeme, $var->span);
                    $uses[] = $amp === null ? $node : new Expr\UnaryNode(operator: TokenKind::Ampersand, operand: $node, prefix: true, nodeSpan: Span::merge($amp->span, $var->span));
                }

                if ($cursor->match(TokenKind::Comma) === null) {
                    break;
                }
            }

            $cursor->expect(TokenKind::RightParen);
        }

        $returnType = $cursor->match(TokenKind::Colon) !== null ? $this->context()->parseTypeDeclaration($cursor) : null;
        $body       = $this->context()->parseBlockStatement($cursor);

        return new Expr\ClosureNode(isStatic: $isStatic, returnsRef: $byRef, params: $params, uses: $uses, returnType: $returnType, body: $body, nodeSpan: Span::merge($start, $body->span()));
    }

    private function parseArrowFunction(TokenCursor $cursor, bool $isStatic, Span $start): Node
    {
        $byRef      = $cursor->match(TokenKind::Ampersand) !== null;
        $params     = $this->context()->parseParameterList($cursor);
        $returnType = $cursor->match(TokenKind::Colon) !== null ? $this->context()->parseTypeDeclaration($cursor) : null;

        $cursor->expect(TokenKind::DoubleArrow);
        $body = $this->parse($cursor);

        return new Expr\ArrowFunctionNode(isStatic: $isStatic, returnsRef: $byRef, params: $params, returnType: $returnType, body: $body, nodeSpan: Span::merge($start, $body->span()));
    }

    private function parseMatch(Token $token, TokenCursor $cursor): Node
    {
        $cursor->expect(TokenKind::LeftParen);
        $subject = $this->parse($cursor);
        $cursor->expect(TokenKind::RightParen);
        $cursor->expect(TokenKind::LeftBrace);

        $arms = [];

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $armStart   = $cursor->current();
            $conditions = $cursor->match(TokenKind::KwDefault) === null ? $this->parseMatchConditions($cursor) : [];

            $cursor->expect(TokenKind::DoubleArrow);
            $body   = $this->parse($cursor);
            $arms[] = new Expr\MatchArmNode(conditions: $conditions, body: $body, nodeSpan: Span::merge($armStart->span, $body->span()));

            if ($cursor->match(TokenKind::Comma) === null) {
                break;
            }
        }

        $close = $cursor->expect(TokenKind::RightBrace);

        return new Expr\MatchNode(subject: $subject, arms: $arms, nodeSpan: Span::merge($token->span, $close->span));
    }

    /**
     * The conditions of a match arm, up to its `=>`; a trailing comma is
     * allowed.
     *
     * @return list<Node>
     */
    private function parseMatchConditions(TokenCursor $cursor): array
    {
        $conditions = [];

        do {
            if ($cursor->check(TokenKind::DoubleArrow)) {
                break; // trailing comma in the condition list
            }

            $conditions[] = $this->parse($cursor);
        } while ($cursor->match(TokenKind::Comma) !== null);

        return $conditions;
    }

    // ── Infix sub-parsers ────────────────────────────────────────────────

    private function parsePipe(Token $token, Node $left, TokenCursor $cursor): Node
    {
        $right = $this->parse($cursor, BindingPower::right($token->kind));

        if ($right instanceof Expr\ArrowFunctionNode && $right->attribute('parenthesized') !== true) {
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Arrow functions on the right hand side of |> must be parenthesized', span: $right->span());
        }

        return new Expr\BinaryNode(operator: $token->kind, left: $left, right: $right, nodeSpan: Span::merge($left->span(), $right->span()));
    }

    private function parseBinary(Token $token, Node $left, TokenCursor $cursor): Node
    {
        if (BindingPower::associativity($token->kind) === OperatorAssociativity::None
            && $left instanceof Expr\BinaryNode
            && $left->attribute('parenthesized') !== true
            && BindingPower::left($left->operator()) === BindingPower::left($token->kind)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::NON_ASSOCIATIVE_CHAIN, message: "Operator '{$token->lexeme}' is non-associative and cannot be chained", span: $token->span);
        }

        $right = $this->parse($cursor, BindingPower::right($token->kind));

        return new Expr\BinaryNode(operator: $token->kind, left: $left, right: $right, nodeSpan: Span::merge($left->span(), $right->span()));
    }

    private function parseAssignment(Token $token, Node $left, TokenCursor $cursor): Node
    {
        // `$a = &$b` needs no special case: nud(&) yields UnaryNode(&).
        if (!self::isAssignable($left)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot assign to this expression', span: $left->span());
        }

        $value = $this->parse($cursor, BindingPower::right($token->kind));

        return new Expr\AssignNode(operator: $token->kind, target: $left, value: $value, nodeSpan: Span::merge($left->span(), $value->span()));
    }

    private function parseCoalesce(Token $token, Node $left, TokenCursor $cursor): Node
    {
        $right = $this->parse($cursor, BindingPower::right($token->kind));

        return new Expr\CoalesceNode(left: $left, right: $right, nodeSpan: Span::merge($left->span(), $right->span()));
    }

    private function parseTernary(Token $token, Node $left, TokenCursor $cursor): Node
    {
        $then = null;

        if ($cursor->match(TokenKind::Colon) === null) {
            $then = $this->parse($cursor);
            $cursor->expect(TokenKind::Colon);
        }

        // PHP 8: only pure `?:` chains may nest without parentheses.
        // Ref: wiki.php.net/rfc/ternary_associativity
        if ($left instanceof Expr\TernaryNode
            && $left->attribute('parenthesized') !== true
            && ($then !== null || $left->thenBranch() !== null)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::TERNARY_CHAIN, message: 'Unparenthesized `a ? b : c ? d : e` is not supported', span: $token->span);
        }

        $else = $this->parse($cursor, BindingPower::right($token->kind));

        return new Expr\TernaryNode(condition: $left, thenBranch: $then, elseBranch: $else, nodeSpan: Span::merge($left->span(), $else->span()));
    }

    private function parseCall(Node $callee, TokenCursor $cursor): Node
    {
        $args  = $this->parseArgumentList(cursor: $cursor, allowPartial: true);
        $close = $cursor->expect(TokenKind::RightParen);
        $call = new Expr\FunctionCallNode(callee: $callee, arguments: $args, nodeSpan: Span::merge($callee->span(), $close->span));

        return PartialApplicationRules::convert($call, $cursor);
    }

    private function parseSubscript(Node $left, TokenCursor $cursor): Node
    {
        $index = $cursor->check(TokenKind::RightBracket) ? null : $this->parse($cursor);
        $close = $cursor->expect(TokenKind::RightBracket);

        return new Expr\ArrayAccessNode(array: $left, index: $index, nodeSpan: Span::merge($left->span(), $close->span));
    }

    private function parseMemberAccess(Token $token, Node $left, TokenCursor $cursor): Node
    {
        [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor);
        $nullSafe = $token->kind === TokenKind::NullsafeArrow;

        if ($cursor->match(TokenKind::LeftParen) !== null) {
            $args  = $this->parseArgumentList(cursor: $cursor, allowPartial: true);
            $close = $cursor->expect(TokenKind::RightParen);
            $call = new Expr\MethodCallNode(object: $left, method: $name, arguments: $args, nullSafe: $nullSafe, nodeSpan: Span::merge($left->span(), $close->span), nameExpression: $nameExpr);

            return PartialApplicationRules::convert($call, $cursor);
        }

        return new Expr\PropertyAccessNode(object: $left, property: $name, nullSafe: $nullSafe, nodeSpan: Span::merge($left->span(), $nameSpan), nameExpression: $nameExpr);
    }

    private function parseStaticAccess(Node $left, TokenCursor $cursor): Node
    {
        [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor);

        if ($cursor->match(TokenKind::LeftParen) !== null) {
            $args  = $this->parseArgumentList(cursor: $cursor, allowPartial: true);
            $close = $cursor->expect(TokenKind::RightParen);
            $call = new Expr\StaticCallNode(class_: $left, method: $name, arguments: $args, nodeSpan: Span::merge($left->span(), $close->span), nameExpression: $nameExpr);

            return PartialApplicationRules::convert($call, $cursor);
        }

        // Class constant, `::class`, or static property `::$prop`
        return new Expr\ClassConstAccessNode(class_: $left, member: $name, nodeSpan: Span::merge($left->span(), $nameSpan), nameExpression: $nameExpr);
    }

    /**
     * Member after `->`, `?->` or `::`: identifier (keywords included),
     * `$variable`, or `{expr}`. Dynamic names are kept as their source
     * form (`$name`) or as `{…}` with the expression in an attribute.
     *
     * @return array{0: string, 1: Span, 2: ?Node}
     */
    private function parseMemberName(TokenCursor $cursor): array
    {
        $token = $cursor->current();

        if ($token->kind === TokenKind::LeftBrace) {
            $cursor->consume();
            $expr  = $this->parse($cursor);
            $close = $cursor->expect(TokenKind::RightBrace);

            return ['{…}', Span::merge($token->span, $close->span), $expr];
        }

        if ($token->kind === TokenKind::Variable) {
            $cursor->consume();

            return [$token->lexeme, $token->span, new Expr\VariableNode($token->lexeme, $token->span)];
        }

        if (self::isIdentifierLike($token)) {
            $cursor->consume();

            return [$token->lexeme, $token->span, null];
        }

        $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Expected member name, got '{$token->lexeme}'", span: $token->span);

        return ['', $token->span, null];
    }

    private function parseArgument(TokenCursor $cursor, bool $allowPartial): Node
    {
        $start = $cursor->current();

        if ($cursor->match(TokenKind::Ellipsis) !== null) {
            if ($allowPartial && self::isRestPlaceholder($cursor)) {
                return new Expr\VariadicPlaceholderNode($start->span);
            }

            $operand = $this->parse($cursor);

            return new Expr\SpreadNode($operand, Span::merge($start->span, $operand->span()));
        }

        // Named argument `name: value` (PHP 8.0); reserved words allowed
        if (self::isIdentifierLike($start) && $cursor->peek(1)->kind === TokenKind::Colon) {
            $cursor->consume();
            $cursor->consume();
            $value = $this->parseArgumentValue($cursor, $allowPartial);

            return new Expr\NamedArgumentNode(name: $start->lexeme, value: $value, nodeSpan: Span::merge($start->span, $value->span()));
        }

        return $this->parseArgumentValue($cursor, $allowPartial);
    }

    private static function isRestPlaceholder(TokenCursor $cursor): bool
    {
        return $cursor->check(TokenKind::RightParen)
            || ($cursor->check(TokenKind::Comma) && $cursor->peek(1)->kind === TokenKind::RightParen);
    }

    private function parseArgumentValue(TokenCursor $cursor, bool $allowPartial): Node
    {
        if ($allowPartial && $cursor->check(TokenKind::Question)) {
            return new Expr\ArgumentPlaceholderNode($cursor->consume()->span);
        }

        return $this->parse($cursor);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private static function isTerminator(TokenKind $kind): bool
    {
        return match ($kind) {
            TokenKind::Semicolon, TokenKind::Comma, TokenKind::RightParen, TokenKind::RightBracket,
            TokenKind::RightBrace, TokenKind::DoubleArrow, TokenKind::Colon, TokenKind::Eof,
            TokenKind::CloseTag, TokenKind::KwAs => true,
            default => false,
        };
    }

    /** Zend `variable`: what may stand left of "=" (incl. destructuring). */
    private static function isAssignable(Node $node): bool
    {
        return $node->attribute('parenthesized') !== true && match (true) {
            $node instanceof Expr\VariableNode,
            $node instanceof Expr\ArrayAccessNode,
            $node instanceof Expr\PropertyAccessNode,
            $node instanceof Expr\ListNode,
            $node instanceof Expr\MethodCallNode,
            $node instanceof Expr\FunctionCallNode,
            $node instanceof Expr\StaticCallNode => true,
            $node instanceof Expr\ArrayLiteralNode => !$node->isLongSyntax(),
            $node instanceof Expr\ClassConstAccessNode => str_starts_with($node->member(), '$'),
            default => false,
        };
    }

    private function missingOperand(TokenCursor $cursor, Token $token, string $what = 'expression'): Node
    {
        $message = "Expected {$what}, got '{$token->lexeme}' ({$token->kind->name})";
        $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: $message, span: $token->span);

        return new ErrorNode(nodeSpan: $token->span, message: $message, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: []);
    }

    private function unexpected(Token $token, TokenCursor $cursor): Node
    {
        $message = "Unexpected '{$token->lexeme}' ({$token->kind->name}) in expression";
        $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: $message, span: $token->span);

        return new ErrorNode(nodeSpan: $token->span, message: $message, code: DiagnosticCode::UNEXPECTED_TOKEN, expected: []);
    }

    private function report(TokenCursor $cursor, int $code, string $message, Span $span): void
    {
        $bag = $cursor->bag();

        if ($bag === null) {
            return;
        }

        $bag->error(code: $code, pass: PassKind::Parse, message: $message, span: $span);
        $bag->suppressCascade(self::CASCADE_WINDOW, $code);
    }

    private function context(): StatementContext
    {
        return $this->context
            ?? throw ConfigurationException::missingStatementContext();
    }
}
