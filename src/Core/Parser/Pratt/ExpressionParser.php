<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser\Pratt;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\ErrorNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\OperatorAssociativity;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Exception\MissingStatementContextException;
use KaririCode\Parser\Core\Parser\Php85CompatibilityRules;
use KaririCode\Parser\Core\Parser\Deprecations;
use KaririCode\Parser\Core\Parser\ModifierRules;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Parser\StatementContext;
use KaririCode\Parser\Core\Parser\WriteContext;
use KaririCode\Parser\Core\Parser\WriteTargets;
use KaririCode\Parser\Core\Token\TokenCursor;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use KaririCode\Parser\Core\Parser\Recovery\ErrorRecovery;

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
 * MissingStatementContextException (PS_9990).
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
 *
 * @internal
 */
final class ExpressionParser
{
    private const int CASCADE_WINDOW = 10;

    /** Mirrors ErrorRecovery::MAX_DEPTH / MAX_CHAIN and BindingPower::ASSIGNMENT so OPcache folds them into literal ints without FETCH_CLASS_CONSTANT. */
    private const int MAX_DEPTH     = 1024;
    private const int MAX_CHAIN     = 8192;
    private const int BP_ASSIGNMENT = 50;

    /** Tokens that end an expression before any operand (missingOperand()). */
    /**
     * Kinds that cannot start an expression: after `yield` they leave it
     * without a value, so `yield * -1` is `(yield) * -1` and `yield & $x`
     * is `(yield) & $x`, as in Zend's grammar.
     */
    private const array TERMINATORS = [
        'Semicolon' => true, 'Comma' => true, 'RightParen' => true, 'RightBracket' => true,
        'RightBrace' => true, 'DoubleArrow' => true, 'Colon' => true, 'Eof' => true,
        'CloseTag' => true, 'KwAs' => true, 'Ampersand' => true,
        'Asterisk' => true, 'Slash' => true, 'Percent' => true, 'Power' => true, 'Concat' => true,
        'Pipe' => true, 'PipeForward' => true, 'Caret' => true, 'ShiftLeft' => true, 'ShiftRight' => true,
        'BoolAnd' => true, 'BoolOr' => true, 'Coalesce' => true, 'Spaceship' => true, 'Question' => true,
        'Equal' => true, 'Identical' => true, 'NotEqual' => true, 'NotIdentical' => true,
        'Less' => true, 'LessEqual' => true, 'Greater' => true, 'GreaterEqual' => true,
        'KwAnd' => true, 'KwOr' => true, 'KwXor' => true, 'KwInstanceof' => true,
    ];

    private const int OPERAND_RULE       = 0;
    private const int OPERAND_TERMINATOR = 1;
    private const int OPERAND_VARIABLE   = 2;
    private const int OPERAND_NAME       = 3;
    private const int OPERAND_LITERAL    = 4;
    private const int OPERAND_ATTRIBUTED = 5;
    private const int OPERAND_STRING     = 6;
    private const int OPERAND_REFERENCE  = 7;
    private const int OPERAND_NUMBER     = 8;

    /**
     * How parse() starts an operand, by kind name: TERMINATORS, the leaves
     * nud() builds from one token, `#[`, `&`, which takes no operator;
     * every other kind through nud().
     */
    private const array OPERANDS = [
        'Semicolon' => self::OPERAND_TERMINATOR, 'Comma' => self::OPERAND_TERMINATOR,
        'RightParen' => self::OPERAND_TERMINATOR, 'RightBracket' => self::OPERAND_TERMINATOR,
        'RightBrace' => self::OPERAND_TERMINATOR, 'DoubleArrow' => self::OPERAND_TERMINATOR,
        'Colon' => self::OPERAND_TERMINATOR, 'Eof' => self::OPERAND_TERMINATOR,
        'CloseTag' => self::OPERAND_TERMINATOR, 'KwAs' => self::OPERAND_TERMINATOR,

        'Variable' => self::OPERAND_VARIABLE,

        'Identifier' => self::OPERAND_NAME, 'QualifiedName' => self::OPERAND_NAME,
        'FullyQualifiedName' => self::OPERAND_NAME, 'RelativeName' => self::OPERAND_NAME,
        'KwSelf' => self::OPERAND_NAME, 'KwParent' => self::OPERAND_NAME, 'KwBool' => self::OPERAND_NAME,
        'KwInt' => self::OPERAND_NAME, 'KwFloat' => self::OPERAND_NAME, 'KwString' => self::OPERAND_NAME,
        'KwVoid' => self::OPERAND_NAME, 'KwNever' => self::OPERAND_NAME, 'KwMixed' => self::OPERAND_NAME,
        'KwIterable' => self::OPERAND_NAME, 'KwObject' => self::OPERAND_NAME, 'KwEnum' => self::OPERAND_NAME,
        'KwReadonly' => self::OPERAND_NAME,

        'KwTrue' => self::OPERAND_LITERAL, 'KwFalse' => self::OPERAND_LITERAL, 'KwNull' => self::OPERAND_LITERAL,

        'LiteralInteger' => self::OPERAND_NUMBER, 'LiteralFloat' => self::OPERAND_NUMBER,
        'MagicClass' => self::OPERAND_NUMBER, 'MagicDir' => self::OPERAND_NUMBER,
        'MagicFile' => self::OPERAND_NUMBER, 'MagicFunction' => self::OPERAND_NUMBER,
        'MagicLine' => self::OPERAND_NUMBER, 'MagicMethod' => self::OPERAND_NUMBER,
        'MagicNamespace' => self::OPERAND_NUMBER, 'MagicTrait' => self::OPERAND_NUMBER,
        'MagicProperty' => self::OPERAND_NUMBER,

        'LiteralString' => self::OPERAND_STRING, 'LiteralEncapsedString' => self::OPERAND_STRING,

        'AttributeStart' => self::OPERAND_ATTRIBUTED,

        'Ampersand' => self::OPERAND_REFERENCE,
    ];


    private readonly StringInterpolation $interpolation;

    /**
     * The last `&&`, `||`, `and` or `or` node built, and its truth
     * (ConstantTruth): the next operator of a chain asks for it.
     */
    private ?Expr\BinaryNode $chain = null;

    private ?bool $chainTruth = null;

    /**
     * The last parenthesized expression parseGrouping() built. A node built
     * on the operand parsed last covers the parentheses when the operand is
     * this one and takes the operand's span() otherwise, without asking each
     * operand for its extent() (ADR-001 amendment).
     */
    public private(set) ?Node $group = null;

    /** Nesting of array/list literals being parsed (destructuring check). */
    private int $arrayDepth = 0;

    /** The unpackings parsed in array literals so far: parseArrayLiteral() checks an array that parsed one. */
    private int $unpacks = 0;

    /**
     * Whether the operands Zend does not compile being parsed lie in an
     * array literal it compiles. Zend evaluates such a literal's elements
     * as constant expressions first (zend_try_ct_eval_array()), and that
     * pass visits both sides of `&&` and `||`.
     */
    private bool $evaluated = false;

    /** True while parsing a foreach target, where `[, $b]` is legal. */
    private bool $allowHoles = false;

    /** Expressions entered and not yet left (ErrorRecovery::MAX_DEPTH). */
    private int $depth = 0;

    /**
     * Operator nodes the infix loop stacked on the longest path of the
     * operands parsed since a frame reset it. Each frame that resets it
     * leaves the larger of its own count and the one it found
     * (ErrorRecovery::MAX_CHAIN).
     */
    private int $stacked = 0;

    /** A node Php85CompatibilityRules reports was built since the last take. */
    private bool $php86Syntax = false;

    /** @var list<AttributeGroupNode> the groups an attributed statement starts with, for the closure that starts it */
    private array $statementGroups = [];

    /** Argument placeholders (`?`, `...`) built so far: calls without one skip PartialApplicationRules. */
    private int $placeholders = 0;

    /**
     * Above zero inside an operand Zend does not compile: the right side
     * of `&&`, `||`, `and` or `or` that a constant left side decides
     * (parseDeadOperand()). Compile errors there are not reported.
     */
    private int $dead = 0;

    /** The left truth that decides each short-circuit operator, by token kind name. */
    private const array SHORT_CIRCUITS = ['BoolAnd' => false, 'KwAnd' => false, 'BoolOr' => true, 'KwOr' => true];

    /** Write targets, `&` operands and appends of the parse (ADR-016). */
    public readonly WriteContext $writes;

    /** Compile-time deprecations of the parse, with the version of each (ADR-016). */
    public readonly Deprecations $deprecations;

    /** @var array<string, int> BindingPower::left() by kind name */
    private readonly array $leftPowers;

    /** @var array<string, int> BindingPower::right() by kind name */
    private readonly array $rightPowers;

    /** Tokens that dereference a variable, which a `clone(...)` call is not. */
    private const array DEREFERENCES = ['Arrow' => true, 'NullsafeArrow' => true, 'DoubleColon' => true, 'LeftBracket' => true, 'LeftParen' => true];

    /** Literals that fold into no string, by kind: a class of none of them is illegal (isIllegalClass()). */
    private const array FOLDED_SCALARS = ['LiteralInteger' => true, 'LiteralFloat' => true, 'KwTrue' => true, 'KwFalse' => true, 'KwNull' => true, 'MagicLine' => true];

    /** The class modifiers Zend's grammar takes before an anonymous class (class_modifier). */
    private const array CLASS_MODIFIERS = ['KwAbstract' => true, 'KwFinal' => true, 'KwReadonly' => true];

    /** Operands Zend dereferences with each of ( [ -> ?-> :: (checkBase() decides the others). */
    private const array BASES = [
        Expr\VariableNode::class => true, Expr\ArrayAccessNode::class => true, Expr\PropertyAccessNode::class => true,
        Expr\MethodCallNode::class => true, Expr\StaticCallNode::class => true, Expr\FunctionCallNode::class => true,
        Expr\ClassConstAccessNode::class => true, Expr\NewNode::class => true, Expr\PartialApplicationNode::class => true,
        ErrorNode::class => true,
    ];

    public function __construct(
        private readonly ?StatementContext $context = null,
    ) {
        $this->interpolation = new StringInterpolation($this);
        $this->writes        = new WriteContext();
        $this->deprecations  = new Deprecations();
        $this->leftPowers    = self::leftPowers();
        $this->rightPowers   = self::rightPowers();
    }

    public function parse(TokenCursor $cursor, int $minBp = 0): Node
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        if ($budget !== null) {
            $budget->enter($cursor->previousSpan());
        }
        ++$this->depth;

        // Operators stacked on the longest path of $left, and the count the
        // enclosing frame had in $this->stacked when this frame reset it.
        // -1: a leaf operand, which parses nothing below it, and no reset.
        $stacked = $outer = -1;

        // Where the nodes the infix rules build on the operand start: the
        // leaf a fast path consumes, or else the operand's extent(), asked
        // at the first operator, over the parentheses of a parenthesized
        // operand (ADR-001 amendment).
        $start = null;

        try {
            // One frame per expression: the prefix rule, then the infix loop
            // of parseInfix() inline (ADR-006: no call per Pratt step).
            // isset() + read, not `??`: compiled inline by the tracing JIT.
            $kinds = $cursor->kinds;
            $pos   = $cursor->position;
            $kind  = isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind();

            // Leaf operands are built here from the current token's lexeme
            // and span, as nud() builds them after advance(): one cursor call
            // instead of four.
            switch (self::OPERANDS[$kind->name] ?? self::OPERAND_RULE) {
                case self::OPERAND_TERMINATOR:
                    $node = $this->missingOperand($cursor, $cursor->reread());
                    if ($budget !== null) {
                        $budget->observe($node);
                    }
                    --$this->depth;
                    if ($budget !== null) {
                        $budget->leave();
                    }

                    return $node;

                case self::OPERAND_VARIABLE:
                    $lexemes = $cursor->lexemes;
                    $lexeme  = isset($lexemes[$pos]) ? $lexemes[$pos] : $cursor->rereadTokenLexeme();

                    if ($budget === null && $lexeme !== '$' && $this->depth < self::MAX_DEPTH) {
                        $left = new Expr\VariableNode($lexeme, $start = $cursor->consumeSpan());

                        break;
                    }

                    $outer         = $this->stacked;
                    $this->stacked = 0;
                    $cursor->advance();
                    $left    = $this->parseVariable(name: $lexeme, span: $start = $cursor->previousSpan(), cursor: $cursor);
                    $stacked = $this->stacked;
                    if ($budget !== null) {
                        $budget->observe($left);
                    }

                    break;

                case self::OPERAND_NAME:
                    $lexemes = $cursor->lexemes;
                    $lexeme  = isset($lexemes[$pos]) ? $lexemes[$pos] : $cursor->rereadTokenLexeme();
                    $left    = new Expr\NameNode($lexeme, $start = $cursor->consumeSpan());
                    if ($budget !== null) {
                        $budget->observe($left);
                    }

                    break;

                case self::OPERAND_LITERAL:
                    $lexemes = $cursor->lexemes;
                    $lexeme  = isset($lexemes[$pos]) ? $lexemes[$pos] : $cursor->rereadTokenLexeme();
                    $left    = new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $start = $cursor->consumeSpan());
                    if ($budget !== null) {
                        $budget->observe($left);
                    }

                    break;

                case self::OPERAND_NUMBER:
                    // $start stays null: Zend dereferences no number and calls no
                    // magic constant, which the first operator checks.
                    $lexemes = $cursor->lexemes;
                    $lexeme  = isset($lexemes[$pos]) ? $lexemes[$pos] : $cursor->rereadTokenLexeme();
                    $left    = new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $cursor->consumeSpan());
                    if ($budget !== null) {
                        $budget->observe($left);
                    }

                    // Only a number starts with a zero here; checkOctal() tells which.
                    if ($lexeme[0] === '0') {
                        $this->checkOctal($cursor, $left);
                    }

                    break;

                case self::OPERAND_STRING:
                    $left = $this->plainString($kind, $cursor);

                    if ($left === null) {
                        $outer         = $this->stacked;
                        $this->stacked = 0;
                        $cursor->advance();
                        $left    = $this->parseStringLiteral($kind, $cursor);
                        $stacked = $this->stacked;
                    }

                    if ($budget !== null) {
                        $budget->observe($left);
                    }

                    break;

                case self::OPERAND_ATTRIBUTED:
                    $outer         = $this->stacked;
                    $this->stacked = 0;
                    $left          = $this->parseAttributedOperand($cursor, $budget);
                    $stacked       = $this->stacked;

                    break;

                case self::OPERAND_REFERENCE:
                    // `& variable` takes no operator: `$a = &$b + 1` adds to the assignment.
                    $outer         = $this->stacked;
                    $this->stacked = 0;
                    $cursor->advance();
                    $left    = $this->nud($kind, $cursor);
                    $stacked = $this->stacked;
                    if ($budget !== null) {
                        $budget->observe($left);
                    }
                    $this->stacked = $stacked > $outer ? $stacked : $outer;
                    --$this->depth;
                    if ($budget !== null) {
                        $budget->leave();
                    }

                    return $left;

                default:
                    $outer         = $this->stacked;
                    $this->stacked = 0;
                    $cursor->advance();
                    $left    = $this->nud($kind, $cursor);
                    $stacked = $this->stacked;
                    if ($budget !== null) {
                        $budget->observe($left);
                    }
            }

            $powers = $this->leftPowers;

            while (true) {
                $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();
                $name  = $kind->name;
                $power = $powers[$name];

                if ($power === 0 || ($power <= $minBp && !($power === self::BP_ASSIGNMENT && self::isAssignable($left)))) {
                    break;
                }

                $cursor->advance();
                if ($start === null) {
                    $start = $this->firstOperator(left: $left, operator: $kind, cursor: $cursor);
                }

                // The node built next stacks on $left: count the operators on
                // its longest path against what its operands report. Below a
                // leaf, save the enclosing frame's count first.
                if ($stacked === -1) {
                    $outer = $this->stacked;
                }

                $this->stacked = 0;

                // led() inline: the infix rule of the operator just consumed.
                $left = match ($name) {
                    'PipeForward'   => $this->parsePipe(kind: $kind, left: $left, cursor: $cursor, start: $start),
                    'Coalesce'      => $this->parseCoalesce(kind: $kind, left: $left, cursor: $cursor, start: $start),
                    'Question'      => $this->parseTernary(question: $cursor->previousHandle(), left: $left, cursor: $cursor, start: $start),
                    'LeftParen'     => $this->parseCall(callee: $left, cursor: $cursor, start: $start),
                    'LeftBracket'   => $this->parseSubscript(left: $left, cursor: $cursor, start: $start),
                    'Arrow'         => $this->parseMemberAccess(nullSafe: false, left: $left, cursor: $cursor, start: $start),
                    'NullsafeArrow' => $this->parseMemberAccess(nullSafe: true, left: $left, cursor: $cursor, start: $start),
                    'DoubleColon'   => $this->parseStaticAccess(left: $left, cursor: $cursor, start: $start),
                    'Increment',
                    'Decrement'     => $this->parsePostfix(kind: $kind, left: $left, cursor: $cursor, start: $start),
                    // The kinds BindingPower binds at ASSIGNMENT.
                    'Assign', 'PlusAssign', 'MinusAssign', 'MulAssign', 'DivAssign',
                    'ModAssign', 'PowAssign', 'ConcatAssign', 'AndAssign', 'OrAssign',
                    'XorAssign', 'ShiftLeftAssign', 'ShiftRightAssign',
                    'CoalesceAssign' => $this->parseAssignment(kind: $kind, left: $left, cursor: $cursor, start: $start),
                    default          => $this->parseBinary(kind: $kind, left: $left, cursor: $cursor, start: $start),
                };
                $stacked = ($this->stacked > $stacked ? $this->stacked : $stacked) + 1;

                // PHP frees a tree recursively in C (ADR-012). Past the limit,
                // report it once: the frames above keep only their own counts.
                if ($stacked > self::MAX_CHAIN) {
                    ErrorRecovery::abandonChain($cursor);
                    $stacked = $outer;
                }

                if ($budget !== null) {
                    $budget->observe($left);
                }
            }

            if ($budget !== null) {
                $budget->observe($left);
            }

            if ($stacked !== -1) {
                $this->stacked = $stacked > $outer ? $stacked : $outer;
            }

            --$this->depth;
            if ($budget !== null) {
                $budget->leave();
            }

            return $left;
        } catch (\Throwable $error) {
            // Not a finally block, which keeps the tracing JIT out of every
            // frame that reaches one (ADR-022). Of what the frame changed,
            // a later parse reads only the depth: an abort ends the
            // budget's parse, and no parse reads the count the top frame
            // leaves. Nothing above throws once a way out has begun.
            --$this->depth;

            throw $error;
        }
    }

    /** `#[…] fn () => …`: attribute groups on a closure or arrow function operand. */
    private function parseAttributedOperand(TokenCursor $cursor, ?ResourceBudget $budget): Node
    {
        $groups = $this->context()->parseAttributeGroups($cursor);
        $token  = $cursor->consume();
        $left   = $this->nud($token->kind, $cursor);

        if (!$left instanceof Expr\ClosureNode && !$left instanceof Expr\ArrowFunctionNode && !$left instanceof ErrorNode) {
            $this->notAttributable($token->kind === TokenKind::KwStatic ? $cursor->reread() : $token, $cursor);
        }

        $left = $left->withAttribute('attributeGroups', $groups);
        $budget?->observe($left);

        return $left;
    }

    /**
     * The expression of a statement after the attribute groups PhpParser
     * read, $kind the token after them: the closure or arrow function that
     * starts it takes them, as in an expression.
     *
     * @param list<AttributeGroupNode> $groups
     */
    public function parseAttributedStatement(TokenCursor $cursor, TokenKind $kind, array $groups): Node
    {
        $closure = $kind === TokenKind::KwStatic ? $cursor->peekKind(1) : $kind;

        if ($closure === TokenKind::KwFunction || $closure === TokenKind::KwFn) {
            $this->statementGroups = $groups;

            return $this->parse($cursor);
        }

        $this->notAttributable($kind === TokenKind::KwStatic ? $cursor->peek(1) : $cursor->current(), $cursor);

        return $this->parse($cursor)->withAttribute('attributeGroups', $groups);
    }

    /** Zend takes attributes only before a closure or an arrow function (`attributes inline_function`). */
    private function notAttributable(Token $token, TokenCursor $cursor): void
    {
        $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Expected 'function' or 'fn' after attributes, got '{$token->lexeme}'", span: $token->span);
    }

    /**
     * `[, $b]` is only legal as a destructuring target (PHP: "Cannot use
     * empty array elements in arrays"). The outermost literal decides.
     */
    /**
     * zend_try_ct_eval_array(): an array of constants, which Zend builds as
     * it compiles it, unpacks arrays only. Not a destructuring list.
     */
    private function checkUnpackedConstants(TokenCursor $cursor, Expr\ArrayLiteralNode $array): void
    {
        if ($cursor->kind() === TokenKind::Assign || !self::isFolded($array)) {
            return;
        }

        /** @var list<Expr\ArrayItemNode> $items isFolded(): an array with a hole is no constant; no analyser carries that check here (E-077). */
        $items = $array->items();
        $first = self::firstUnpackedScalar($items);

        if ($first !== null) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Only arrays and Traversables can be unpacked, {$first[1]} given", span: $first[0]->span());
        }
    }

    /**
     * The first item of $items that unpacks a scalar, and that scalar's name.
     *
     * @param list<Expr\ArrayItemNode> $items
     *
     * @return array{Expr\ArrayItemNode, string}|null
     */
    private static function firstUnpackedScalar(array $items): ?array
    {
        foreach ($items as $item) {
            $value = $item->isUnpack() ? FoldedScalar::name($item->value()) : null;

            if ($value !== null) {
                return [$item, $value];
            }
        }

        return null;
    }

    private function checkArrayHoles(TokenCursor $cursor, Expr\ArrayLiteralNode $array): void
    {
        if ($this->arrayDepth === 0 && !$this->allowHoles && $cursor->kind() !== TokenKind::Assign && self::hasHoles($array)) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::EMPTY_ARRAY_ELEMENT, message: 'Cannot use empty array elements in arrays', span: $array->span());
        }
    }

    /**
     * The operators binding tighter than `clone` after its parenthesised
     * operand: postfix `++` and `--`, calls, subscripts and member access,
     * then an assignment to what they built. The infix loop of parse(),
     * with the clone binding power as its minimum.
     */
    /** $start is the handle of the `(` the operand starts at. */
    private function parseCloneTail(TokenCursor $cursor, Node $left, Span|int $start): Node
    {
        $budget = $cursor->budget;
        // What parseClone() parsed is the operand the tail stacks on.
        $operand   = $this->stacked;
        $startSpan = null;

        while (true) {
            $kind = $cursor->kind();

            if ($this->leftPowers[$kind->name] <= BindingPower::PREFIX_CLONE
                && !(BindingPower::isAssignment($kind) && self::isAssignable($left))) {
                break;
            }

            $cursor->advance();
            $startSpan ??= $cursor->spanOf($start);
            $left = match ($kind->name) {
                'LeftParen'     => $this->parseCall(callee: $left, cursor: $cursor, start: $startSpan),
                'LeftBracket'   => $this->parseSubscript(left: $left, cursor: $cursor, start: $startSpan),
                'Arrow'         => $this->parseMemberAccess(nullSafe: false, left: $left, cursor: $cursor, start: $startSpan),
                'NullsafeArrow' => $this->parseMemberAccess(nullSafe: true, left: $left, cursor: $cursor, start: $startSpan),
                'DoubleColon'   => $this->parseStaticAccess(left: $left, cursor: $cursor, start: $startSpan),
                'Increment',
                'Decrement'     => $this->parsePostfix(kind: $kind, left: $left, cursor: $cursor, start: $startSpan),
                default         => $this->parseAssignment(kind: $kind, left: $left, cursor: $cursor, start: $startSpan),
            };
            $this->stackOne($operand, $cursor);
            $budget?->observe($left);
        }

        return $left;
    }

    /**
     * One more operator stacked by a loop outside parse(): the tail of
     * `clone (…)`, or the class reference of `new`. $this->stacked holds
     * the count of the node it stacks on, raised by what the rule parsed
     * below it. Past ErrorRecovery::MAX_CHAIN, the rest of the source is
     * skipped and the count falls back to $operand, where the loop started,
     * as parse() falls back to the enclosing frame's count.
     */
    private function stackOne(int $operand, TokenCursor $cursor): void
    {
        ++$this->stacked;

        if ($this->stacked > self::MAX_CHAIN) {
            ErrorRecovery::abandonChain($cursor);
            $this->stacked = $operand;
        }
    }

    /**
     * Arguments after an already consumed "(" — the caller expects ")".
     *
     * @return list<Node>
     */
    public function parseArgumentList(TokenCursor $cursor, bool $allowPartial = false): array
    {
        $kinds = $cursor->kinds;
        $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

        if ($kind->name === 'RightParen') {
            return [];
        }

        // First-class callable syntax `f(...)` — PHP 8.1
        // Ref: wiki.php.net/rfc/first_class_callable_syntax
        if ($kind->name === 'Ellipsis' && $cursor->peekKind(1)->name === 'RightParen') {
            ++$this->placeholders;

            return [new Expr\VariadicPlaceholderNode($cursor->consumeSpan())];
        }

        $args = $this->parseArguments($cursor, $allowPartial);

        // `f(...,)`: only a lone rest placeholder can carry that comma.
        return \count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode ? $this->markCallableTrailingComma($args[0], $cursor) : $args;
    }

    /**
     * The arguments up to the ")" or a missing ",".
     *
     * @return list<Node>
     */
    private function parseArguments(TokenCursor $cursor, bool $allowPartial): array
    {
        $args   = [];
        $writes = $this->writes;
        $kinds  = $cursor->kinds;

        while (true) {
            $kind = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

            if ($kind->name === 'RightParen' || $kind->name === 'Eof') {
                break;
            }

            $arg    = $this->parseArgument($cursor, $allowPartial);
            $args[] = $arg;

            // An argument PHP may pass by reference writes its appends (BP_VAR_FUNC_ARG).
            if ($writes->pending !== []) {
                $writes->settleArgument($arg instanceof Expr\NamedArgumentNode ? $arg->value() : $arg, $cursor);
            }

            $next = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

            if ($next->name !== 'Comma') {
                break;
            }

            $cursor->advance();
        }

        return $args;
    }

    /**
     * Whether a node that Php85CompatibilityRules reports (partial
     * application, `f(...,)`, a readonly anonymous class) was built since
     * the last call; resets the flag. Without one, that pass has nothing
     * to report on the expressions.
     *
     * @internal
     */
    /**
     * The arguments of an attribute: Zend cannot create a closure there.
     *
     * @return list<Node>
     */
    public function parseAttributeArguments(TokenCursor $cursor): array
    {
        return $this->closurelessArguments(cursor: $cursor, message: 'Cannot create Closure as attribute argument');
    }

    /**
     * Arguments after an already consumed "(", reported at their first
     * placeholder: Zend creates a closure only from a call, and reports
     * one an attribute or a `new` would create (zend_compile_call_common()).
     *
     * @return list<Node>
     */
    private function closurelessArguments(TokenCursor $cursor, string $message): array
    {
        $placeholders = $this->placeholders;
        $args         = $this->parseArgumentList($cursor, true);
        $placeholder  = $this->placeholders === $placeholders ? null : PartialApplicationRules::firstPlaceholder($args);

        if ($placeholder !== null) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: $message, span: $placeholder->span());
        }

        return $args;
    }

    public function takePhp86Syntax(): bool
    {
        $seen              = $this->php86Syntax;
        $this->php86Syntax = false;

        return $seen;
    }

    /**
     * Records that the syntax pass built a node Php85CompatibilityRules
     * reports: statement parsing (classes, properties) notes its own here.
     *
     * @internal
     */
    public function notePhp86Syntax(): void
    {
        $this->php86Syntax = true;
    }

    /** @return list<Node> the lone rest placeholder, marked when a comma follows it */
    private function markCallableTrailingComma(Expr\VariadicPlaceholderNode $placeholder, TokenCursor $cursor): array
    {
        if ($cursor->previousKind() !== TokenKind::Comma) {
            return [$placeholder];
        }

        $this->php86Syntax = true;

        return [$placeholder->withAttribute('trailingComma', true)];
    }

    /**
     * A call whose arguments hold a placeholder: its partial application,
     * and what Zend reports compiling it (not in an operand it skips).
     */
    private function partialApplication(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $call, TokenCursor $cursor): Node
    {
        $message = PartialApplicationRules::violation($call, $cursor->budget);
        if ($message !== null) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: $message, span: $call->span());
        }
        $node = PartialApplicationRules::convert($call);

        if ($node !== $call) {
            $this->php86Syntax = true;
        }

        return $node;
    }

    /** A class/interface/trait name (identifier-like or qualified). */
    public function parseName(TokenCursor $cursor): Node
    {
        $kind   = $cursor->kind();
        $lexeme = $cursor->rereadLexeme();

        if (TokenClass::isName($kind, $lexeme)) {
            return new Expr\NameNode($lexeme, $cursor->consumeSpan());
        }

        return $this->missingOperand(cursor: $cursor, token: $cursor->reread(), what: 'name');
    }

    /** Parses a foreach key/value target, where `[, $b]` is legal. */
    public function parseTarget(TokenCursor $cursor): Node
    {
        $previous         = $this->allowHoles;
        $this->allowHoles = true;

        try {
            $node = $this->parse($cursor);
        } catch (\Throwable $error) {
            $this->allowHoles = $previous;

            throw $error;
        }

        $this->allowHoles = $previous;

        return $node;
    }

    /** Class, interface, trait, attribute or caught-exception name. */
    public function parseClassName(TokenCursor $cursor): Node
    {
        if (TokenClass::isClassName($cursor->kind())) {
            $name = $cursor->rereadLexeme();

            return new Expr\NameNode($name, $cursor->consumeSpan());
        }

        return $this->missingOperand(cursor: $cursor, token: $cursor->reread(), what: 'class name');
    }

    /** Reserved words are not class names (`enum` is contextual). */
    public static function isClassNameToken(Token $token): bool
    {
        return TokenClass::isClassName($token->kind);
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
        return TokenClass::isType($token->kind);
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
        return TokenClass::isLabel($token->lexeme);
    }

    public static function isNameToken(Token $token): bool
    {
        return TokenClass::isName($token->kind, $token->lexeme);
    }

    // ── Prefix dispatch (nud) ────────────────────────────────────────────

    /**
     * Prefix rule of the token just consumed ($cursor->previous()). Names,
     * variables and literals read its lexeme and span directly; the other
     * rules take the token itself.
     */
    private function nud(TokenKind $kind, TokenCursor $cursor): Node
    {
        return match ($kind->name) {
            'Variable' => $this->parseVariable(name: $cursor->previousLexeme(), span: $cursor->previousSpan(), cursor: $cursor),

            // Semi-reserved words behave as names in expression position
            'Identifier', 'QualifiedName', 'FullyQualifiedName',
            'RelativeName', 'KwSelf', 'KwParent', 'KwBool',
            'KwInt', 'KwFloat', 'KwString', 'KwVoid',
            'KwNever', 'KwMixed', 'KwIterable', 'KwObject',
            'KwEnum', 'KwReadonly'
                => new Expr\NameNode($cursor->previousLexeme(), $cursor->previousSpan()),

            'LiteralInteger' => $this->checkOctal($cursor, new Expr\LiteralNode(literalKind: $kind, value: $cursor->previousLexeme(), nodeSpan: $cursor->previousSpan())),

            'LiteralFloat',
            'KwTrue', 'KwFalse', 'KwNull',
            'MagicClass', 'MagicDir', 'MagicFile', 'MagicFunction',
            'MagicLine', 'MagicMethod', 'MagicNamespace', 'MagicTrait',
            'MagicProperty'
                => new Expr\LiteralNode(literalKind: $kind, value: $cursor->previousLexeme(), nodeSpan: $cursor->previousSpan()),

            'LiteralString', 'LiteralEncapsedString' => $this->parseStringLiteral($kind, $cursor),

            // The frequent rules that need only the token's span: a handle,
            // no Token object.
            'LeftParen'   => $this->parseGrouping($cursor->previousHandle(), $cursor),
            'LeftBracket' => $this->parseArrayLiteral(open: $cursor->previousHandle(), cursor: $cursor, close: TokenKind::RightBracket, long: false),
            'KwNew'       => $this->parseNew($cursor->previousHandle(), $cursor),
            'BoolNot'     => $this->parseUnary(operator: $kind, start: $cursor->previousHandle(), cursor: $cursor, bp: BindingPower::PREFIX_NOT),
            'KwIsset'     => $this->parseIsset($cursor->previousHandle(), $cursor),

            default => $this->nudToken($cursor->previous(), $cursor),
        };
    }

    /**
     * A string operand at the cursor that does not interpolate, built at
     * once as parseStringLiteral() builds it after advance(); null, with
     * the cursor unmoved, for any other.
     */
    private function plainString(TokenKind $kind, TokenCursor $cursor): ?Expr\LiteralNode
    {
        $lexeme = isset($cursor->lexemes[$cursor->position]) ? $cursor->lexemes[$cursor->position] : $cursor->rereadTokenLexeme();
        $first  = $lexeme !== '' ? $lexeme[0] : '';

        if ($kind->name === 'LiteralString' && $first === "'") {
            return new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $cursor->consumeSpan());
        }

        if ($cursor->budget === null && $first !== '`' && !\str_contains($lexeme, '$')) {
            $node = new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $cursor->consumeSpan());

            // A plain double-quoted string can only hold a bad `\u{…}` escape.
            if ($first !== '"' || \str_contains($lexeme, '\\u{')) {
                $this->checkLiteral(cursor: $cursor, node: $node, interpolated: false);
            }

            return $node;
        }

        return null;
    }

    /**
     * Single-quoted strings and nowdocs never interpolate
     * (StringInterpolation::layout()), nor a string with no `$`; backticks
     * always build a node, and with a budget the scan's checkpoints run.
     */
    private function parseStringLiteral(TokenKind $kind, TokenCursor $cursor): Node
    {
        $lexeme = $cursor->previousLexeme();
        $first  = $lexeme[0] ?? '';

        if ($kind === TokenKind::LiteralString && $first === "'") {
            return new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $cursor->previousSpan());
        }

        $interpolated = $cursor->budget !== null || $first === '`' || \str_contains($lexeme, '$');
        $node         = $interpolated ? $this->parseInterpolation($cursor) : new Expr\LiteralNode(literalKind: $kind, value: $lexeme, nodeSpan: $cursor->previousSpan());

        // A plain double-quoted string can only hold a bad `\u{…}` escape.
        if ($first !== '"' || \str_contains($lexeme, '\\u{')) {
            $this->checkLiteral(cursor: $cursor, node: $node, interpolated: $interpolated);
        }

        return $node;
    }

    /** The literal just consumed, scanned for interpolations; one without any stays a LiteralNode. */
    private function parseInterpolation(TokenCursor $cursor): Expr\InterpolatedStringNode|Expr\LiteralNode
    {
        $token = $cursor->previous();

        return $this->interpolation->parse(token: $token, bag: $cursor->bag(), budget: $cursor->budget)
            ?? new Expr\LiteralNode(literalKind: $token->kind, value: $token->lexeme, nodeSpan: $token->span);
    }

    /**
     * What Zend's scanner rejects in a literal other than a single-quoted
     * string (LiteralRules): a bad `\u{…}` escape (not in a nowdoc), and
     * the indentation of a nowdoc, or of a heredoc that StringInterpolation
     * did not scan; it checks the heredocs it scans, knowing where their
     * code runs.
     */
    private function checkLiteral(TokenCursor $cursor, Expr\LiteralNode|Expr\InterpolatedStringNode $node, bool $interpolated): void
    {
        $problem = LiteralRules::problem($node instanceof Expr\LiteralNode ? $node->value() : $node->raw(), $interpolated);

        if ($problem !== null) {
            $this->report(cursor: $cursor, code: $problem[0], message: $problem[1], span: $node->span());
        }
    }

    private function nudToken(Token $token, TokenCursor $cursor): Node
    {
        return match ($token->kind->name) {
            'KwStatic' => $this->parseStaticPrefix($token, $cursor),

            'Minus', 'Plus', 'Tilde', 'At'
                => $this->parseUnary(operator: $token->kind, start: $token->span, cursor: $cursor, bp: BindingPower::PREFIX_UNARY),
            'Increment', 'Decrement' => $this->parsePrefix($token, $cursor),
            'Ampersand' => $this->parseReference($token, $cursor),

            'CastInt', 'CastFloat', 'CastString', 'CastBool',
            'CastArray', 'CastObject', 'CastUnset'
                => $this->parseCast($token, $cursor),

            'KwArray'     => $this->parseLongArray($token, $cursor),
            'KwList'      => $this->parseList($token, $cursor),
            'KwEmpty'     => $this->parseEmpty($token, $cursor),
            'KwEval'      => $this->parseEval($token, $cursor),
            'KwExit'      => $this->parseExit($token, $cursor),
            'KwPrint'     => $this->parsePrint($token, $cursor),
            'KwInclude', 'KwIncludeOnce', 'KwRequire', 'KwRequireOnce'
                => $this->parseInclude($token, $cursor),
            'KwClone'     => $this->parseClone($token, $cursor),
            'KwThrow'     => $this->parseUnary(operator: $token->kind, start: $token->span, cursor: $cursor, bp: BindingPower::LOWEST),
            'KwYield'     => $this->parseYield($token, $cursor),
            'KwYieldFrom' => $this->parseYieldFrom($token, $cursor),
            'KwFunction'  => $this->parseClosure(cursor: $cursor, isStatic: false, start: $token->span),
            'KwFn'        => $this->parseArrowFunction(cursor: $cursor, isStatic: false, start: $token->span),
            'KwMatch'     => $this->parseMatch($token, $cursor),

            default => $this->unexpected($token, $cursor),
        };
    }

    // ── Prefix sub-parsers ───────────────────────────────────────────────

    private function parseVariable(string $name, Span $span, TokenCursor $cursor): Node
    {
        if ($this->depth >= ErrorRecovery::MAX_DEPTH) {
            return ErrorRecovery::abandon($cursor);
        }

        $budget = $cursor->budget;
        $budget?->enter($cursor->previousSpan());
        ++$this->depth;

        try {
            return $name !== '$' ? new Expr\VariableNode($name, $span) : $this->parseVariableVariable($span, $cursor);
        } finally {
            --$this->depth;
            $budget?->leave();
        }
    }

    private function parseVariableVariable(Span $span, TokenCursor $cursor): Node
    {
        // Variable variables: $$name and braced name expressions.
        if ($cursor->check(TokenKind::Variable)) {
            $variable = $cursor->consume();
            $inner    = $this->parseVariable(name: $variable->lexeme, span: $variable->span, cursor: $cursor);
            if ($inner instanceof ErrorNode) {
                return $inner;
            }

            $merged = Span::merge($span, $inner->span());

            if ($inner instanceof Expr\VariableNode && $inner->nameExpression() === null) {
                return new Expr\VariableNode('$' . $inner->name(), $merged);
            }

            return new Expr\VariableNode(name: '${…}', nodeSpan: $merged, nameExpression: $inner);
        }

        if ($cursor->check(TokenKind::LeftBrace)) {
            $cursor->advance();
            $inner = $this->parse($cursor);
            $close = $cursor->expectHandle(TokenKind::RightBrace);

            return new Expr\VariableNode(name: '${…}', nodeSpan: $cursor->join($span, $close), nameExpression: $inner);
        }

        return $this->unexpected($cursor->previous(), $cursor);
    }

    private function parseStaticPrefix(Token $token, TokenCursor $cursor): Node
    {
        if ($cursor->accept(TokenKind::KwFunction)) {
            return $this->parseClosure(cursor: $cursor, isStatic: true, start: $token->span);
        }

        if ($cursor->accept(TokenKind::KwFn)) {
            return $this->parseArrowFunction(cursor: $cursor, isStatic: true, start: $token->span);
        }

        return new Expr\NameNode($token->lexeme, $token->span);
    }

    /**
     * A prefix operator; $start is the operator token's span or handle.
     * Each operator of a run, `~~~$a`, is one level of recursion, so a run
     * counts against ErrorRecovery::MAX_DEPTH; Zend's parser takes
     * thousands (php-src stack_limit_013).
     */
    private function parseUnary(TokenKind $operator, Span|int $start, TokenCursor $cursor, int $bp): Node
    {
        $operand = $this->parse($cursor, $bp);

        return new Expr\UnaryNode(operator: $operator, operand: $operand, prefix: true, nodeSpan: $cursor->join($start, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    /** `&` and the variable it references: the construct that takes it checks it, or WriteContext::settle(). */
    private function parseReference(Token $token, TokenCursor $cursor): Node
    {
        $operand = $this->parse($cursor, BindingPower::PREFIX_VARIABLE);
        $node    = new Expr\UnaryNode(operator: TokenKind::Ampersand, operand: $operand, prefix: true, nodeSpan: Span::merge($token->span, ($operand === $this->group ? $operand->extent() : $operand->span())));
        $this->writes->note($node);

        return $node;
    }

    /** `++` or `--` before a variable. */
    private function parsePrefix(Token $token, TokenCursor $cursor): Node
    {
        $operand = $this->parse($cursor, BindingPower::PREFIX_VARIABLE);
        $this->writes->checkModified($operand, $cursor);

        return new Expr\UnaryNode(operator: $token->kind, operand: $operand, prefix: true, nodeSpan: Span::merge($token->span, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    /** `++` or `--` after a variable, just consumed. */
    private function parsePostfix(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $this->writes->checkModified($left, $cursor);
        $node = new Expr\UnaryNode(operator: $kind, operand: $left, prefix: false, nodeSpan: $cursor->joinPrevious($start));

        // Zend dereferences no postfix ++ or --. The loop reads that token again.
        if (isset(self::DEREFERENCES[$cursor->kind()->name])) {
            $this->unexpected($cursor->reread(), $cursor);
        }

        return $node;
    }

    /** What isset() takes: a variable, a dimension or a property, in parentheses or not (zend_is_variable()). */
    private static function isIssetable(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\VariableNode, $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\PropertyAccessNode => true,
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$'),
            default => false,
        };
    }

    private function parseClone(Token $token, TokenCursor $cursor): Node
    {
        if (!$cursor->accept(TokenKind::LeftParen)) {
            return $this->parseUnary(operator: $token->kind, start: $token->span, cursor: $cursor, bp: BindingPower::PREFIX_CLONE);
        }

        $open = $cursor->previousHandle();

        // PHP 8.6 applies clone() partially, as any function: `clone(?)`.
        $placeholders  = $this->placeholders;
        $args          = $this->parseArgumentList($cursor, true);
        $trailingComma = $cursor->previousKind() === TokenKind::Comma;
        $close         = $cursor->expectHandle(TokenKind::RightParen);

        if (\count($args) === 1 && !$trailingComma && self::isCloneOperand($args[0])) {
            $group = $args[0]->withAttribute('parenthesized', true)->withAttribute('parenthesizedSpan', $cursor->join($open, $close));
            $cursor->budget?->observe($group);
            $operand = $this->parseCloneTail(cursor: $cursor, left: $group, start: $open);

            // The group is not parseGrouping()'s: ask it.
            return new Expr\UnaryNode(operator: $token->kind, operand: $operand, prefix: true, nodeSpan: Span::merge($token->span, $operand->extent()));
        }

        $callee = (new Expr\NameNode($token->lexeme, $token->span))->withAttribute('intrinsicGlobal', true);
        $call = new Expr\FunctionCallNode(callee: $callee, arguments: $args, nodeSpan: $cursor->join($token->span, $close));
        $call = $trailingComma ? $call->withAttribute('trailingComma', true) : $call;
        $node = $this->placeholders === $placeholders ? $call : $this->partialApplication($call, $cursor);

        // The call is an expression, not a variable: Zend's grammar has no
        // `clone($a, [])->p`, `[`, `(` or `::` after it.
        if (isset(self::DEREFERENCES[$cursor->kind()->name])) {
            $this->unexpected($cursor->reread(), $cursor);
        }

        return $node;
    }

    private static function isCloneOperand(Node $node): bool
    {
        return !$node instanceof Expr\NamedArgumentNode
            && !$node instanceof Expr\SpreadNode
            && !$node instanceof Expr\VariadicPlaceholderNode
            && !$node instanceof Expr\ArgumentPlaceholderNode;
    }

    private function parseCast(Token $token, TokenCursor $cursor): Node
    {
        $this->deprecations->noteCast($token);

        if ($token->kind === TokenKind::CastUnset) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'The (unset) cast is no longer supported', span: $token->span);
        }

        $operand = $this->parse($cursor, BindingPower::PREFIX_UNARY);

        return new Expr\CastNode(castKind: $token->kind, operand: $operand, nodeSpan: Span::merge($token->span, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    /** `(expr)`: the expression keeps its span, and the span of the parentheses goes with it (Node::extent()). */
    private function parseGrouping(Span|int $open, TokenCursor $cursor): Node
    {
        $inner = $this->parse($cursor);

        return $this->group = $inner->withAttribute('parenthesized', true)->withAttribute('parenthesizedSpan', $cursor->joinExpect($open, TokenKind::RightParen));
    }

    private function parseLongArray(Token $token, TokenCursor $cursor): Node
    {
        if (!$cursor->accept(TokenKind::LeftParen)) {
            return $this->unexpected($token, $cursor);
        }

        return $this->parseArrayLiteral(open: $token->span, cursor: $cursor, close: TokenKind::RightParen, long: true);
    }

    /** $open is the opening token's span or handle; nud() builds every array literal here. */
    private function parseArrayLiteral(Span|int $open, TokenCursor $cursor, TokenKind $close, bool $long): Node
    {
        $unpacks = $this->unpacks;
        $items   = $this->parseArrayItems($cursor, $close);
        $array   = new Expr\ArrayLiteralNode(items: $items, nodeSpan: $cursor->joinExpect($open, $close), longSyntax: $long);
        $this->checkArrayHoles($cursor, $array);

        if ($this->unpacks > $unpacks) {
            $this->checkUnpackedConstants($cursor, $array);
        }
        // An array literal Zend compiles as a value, outside any other: it evaluates it first.
        if ($this->arrayDepth === 0 && ($this->writes->pending !== [] || $this->writes->held !== []) && !$this->allowHoles && $cursor->kind() !== TokenKind::Assign) {
            $this->writes->evaluateArray($array, $cursor);
        }

        return $array;
    }

    private function parseList(Token $token, TokenCursor $cursor): Node
    {
        $cursor->expectKind(TokenKind::LeftParen);
        $items = $this->parseArrayItems($cursor, TokenKind::RightParen);
        $list  = new Expr\ListNode($items, $cursor->joinExpect($token->span, TokenKind::RightParen));
        $this->writes->note($list);

        return $list;
    }

    /** @return list<Expr\ArrayItemNode|null> null = skipped slot (`[, $b]`) */
    private function parseArrayItems(TokenCursor $cursor, TokenKind $close): array
    {
        ++$this->arrayDepth;

        try {
            $items = [];

            while (!$cursor->check($close) && ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) !== TokenKind::Eof) {
                // A read of its own, as every test makes on the streaming path,
                // where each read counts toward the budget's checkpoints.
                $kind = $cursor->kinds[$cursor->position] ?? $cursor->tokenKind();

                if ($kind === TokenKind::Comma) {
                    $items[] = null;
                    $cursor->advance();

                    continue;
                }

                $items[] = $this->parseArrayItem($cursor);

                if (!(($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Comma && $cursor->step())) {
                    break;
                }
            }
        } catch (\Throwable $error) {
            --$this->arrayDepth;

            throw $error;
        }

        --$this->arrayDepth;

        return $items;
    }

    private function parseArrayItem(TokenCursor $cursor): Expr\ArrayItemNode
    {
        $start = $cursor->currentHandle();

        if ((($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Ellipsis && $cursor->step())) {
            ++$this->unpacks;
            $value = $this->parse($cursor);

            return new Expr\ArrayItemNode(key: null, value: $value, unpack: true, nodeSpan: $cursor->join($start, ($value === $this->group ? $value->extent() : $value->span())));
        }

        $value = $this->parse($cursor);
        $key   = null;

        if ((($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::DoubleArrow && $cursor->step())) {
            $key   = $value;
            $value = $this->parse($cursor);
        }

        if ($this->writes->pending !== []) {
            $this->writes->markElement($value);
        }

        return new Expr\ArrayItemNode(key: $key, value: $value, unpack: false, nodeSpan: $cursor->join($start, ($value === $this->group ? $value->extent() : $value->span())));
    }

    /** $start is the `isset` token's span or handle. */
    private function parseIsset(Span|int $start, TokenCursor $cursor): Node
    {
        $cursor->expectKind(TokenKind::LeftParen);
        $vars = [];

        while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
            $var    = $this->parse($cursor);
            $vars[] = $var;
            $this->writes->readInIsset($var);

            if (!self::isIssetable($var)) {
                $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot use isset() on the result of an expression (you can use "null !== expression" instead)', span: $var->span());
            }

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        return new Expr\IssetNode($vars, $cursor->joinExpect($start, TokenKind::RightParen));
    }

    private function parseEmpty(Token $token, TokenCursor $cursor): Expr\EmptyNode
    {
        [$operand, $span] = $this->parseParenthesizedOperand($token, $cursor);
        $this->writes->readInIsset($operand);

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
        $cursor->expectKind(TokenKind::LeftParen);
        $operand = $this->parse($cursor);

        return [$operand, $cursor->joinExpect($token->span, TokenKind::RightParen)];
    }

    private function parseExit(Token $token, TokenCursor $cursor): Node
    {
        if (!$cursor->accept(TokenKind::LeftParen)) {
            return new Expr\ExitNode(null, $token->span);
        }

        // PHP 8.4 made exit() a function: `exit(...)` is its first-class callable.
        if ($cursor->check(TokenKind::Ellipsis) && $cursor->peekKind(1) === TokenKind::RightParen) {
            $placeholder = new Expr\VariadicPlaceholderNode($cursor->consumeSpan());
            $call        = new Expr\FunctionCallNode(callee: new Expr\NameNode($token->lexeme, $token->span), arguments: [$placeholder], nodeSpan: $cursor->joinExpect($token->span, TokenKind::RightParen));

            // Zend has no dereference after `exit(...)`, unlike a call.
            if (isset(self::DEREFERENCES[$cursor->kind()->name])) {
                $this->unexpected($cursor->reread(), $cursor);
            }

            return $call;
        }

        $operand = $cursor->check(TokenKind::RightParen) ? null : $this->parse($cursor);

        return new Expr\ExitNode($operand, $cursor->joinExpect($token->span, TokenKind::RightParen));
    }

    /**
     * The extent the nodes built on $left start from, asked at its first
     * operator, which was just read: the operand is one no fast path of
     * parse() built, a string or a number. A dereference takes only what
     * Zend's grammar dereferences; the usual operands pass with one isset()
     * (checkBase()), and the fast paths' variables, names, true, false and
     * null, which take every dereference, never come here.
     */
    private function firstOperator(Node $left, TokenKind $operator, TokenCursor $cursor): Span
    {
        if (isset(self::DEREFERENCES[$operator->name]) && !isset(self::BASES[$left::class])) {
            $this->checkBase(left: $left, operator: $operator, cursor: $cursor);
        }

        return $left->extent();
    }

    /**
     * $left before ( [ -> ?-> or ::, the operator just read, where Zend's
     * grammar takes only a variable, a call, a constant, a class constant,
     * a `new`, a string, an array literal or an expression in parentheses
     * (`callable_expr`, `array_object_dereferenceable`): not a closure, a
     * match, isset(), empty(), exit, eval(), a number, a heredoc, backticks
     * or a postfix `++`. A magic constant is no callable and no class, an
     * array no class (Zend's compile error), and `static` takes only `::`.
     * The tree keeps the dereference.
     */
    private function checkBase(Node $left, TokenKind $operator, TokenCursor $cursor): void
    {
        // A compile error, which an operand Zend does not compile keeps. Such a
        // class, an array or in parentheses, takes `::` (the match below).
        if ($operator === TokenKind::DoubleColon && self::isIllegalClass($left, $cursor)) {
            $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Illegal class name', span: $left->span());
        }

        $base = match (true) {
            $left->attribute('parenthesized') === true => true,
            $left instanceof Expr\NameNode => $operator === TokenKind::DoubleColon || \strtolower($left->name()) !== 'static',
            $left instanceof Expr\LiteralNode => self::literalBase($left, $operator),
            $left instanceof Expr\InterpolatedStringNode => $left->interpolationKind() === InterpolationKind::DoubleQuoted,
            $left instanceof Expr\ArrayLiteralNode => true,
            default => false,
        };

        if (!$base) {
            $token = $cursor->previous();
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Unexpected '{$token->lexeme}' ({$operator->name}) in expression", span: $token->span);
        }
    }

    /**
     * A class Zend folds, while it compiles, into a value that is no
     * string: in parentheses a number, and before a member other than
     * `class` also true, false, null or __LINE__ in parentheses (bare,
     * true, false and null are class names) or an array of constants
     * (isFolded()). `::class` on those has other messages, by where it
     * stands (ConstantExpressionRules has those of constant expressions).
     * A class Zend folds from an operation, such as `(1 + 2)::C`, is the
     * type checker's: in a constant expression its errors differ.
     */
    private static function isIllegalClass(Node $left, TokenCursor $cursor): bool
    {
        // The member, `class` or another, is read only for the classes it decides.
        if ($left instanceof Expr\ArrayLiteralNode) {
            return self::isFolded($left) && $cursor->kind() !== TokenKind::KwClass;
        }

        if (!$left instanceof Expr\LiteralNode || $left->attribute('parenthesized') !== true) {
            return false;
        }

        $kind = $left->literalKind();

        return $kind === TokenKind::LiteralInteger || $kind === TokenKind::LiteralFloat || (isset(self::FOLDED_SCALARS[$kind->name]) && $cursor->kind() !== TokenKind::KwClass);
    }

    /**
     * A constant, a string or an array of them (keys, values and
     * unpackings): what Zend folds into a value (FoldedScalar::name()). An array
     * holding a variable, a call, a constant or a reference waits for run
     * time, and is a class then (`[$a]::C` compiles).
     */
    private static function isFolded(Node $node): bool
    {
        if (!$node instanceof Expr\ArrayLiteralNode) {
            return FoldedScalar::name($node) !== null;
        }

        foreach ($node->items() as $item) {
            if ($item === null || !self::isFolded($item->value()) || ($item->key() !== null && !self::isFolded($item->key()))) {
                return false;
            }
        }

        return true;
    }

    /** A string, but no heredoc or nowdoc; true, false and null, which Zend reads as names; a magic constant before [ -> ?->. */
    private static function literalBase(Expr\LiteralNode $left, TokenKind $operator): bool
    {
        $value = $left->value();

        return match ($left->literalKind()) {
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => !\str_starts_with(\ltrim($value, 'bB'), '<<<'),
            TokenKind::KwTrue, TokenKind::KwFalse, TokenKind::KwNull => true,
            TokenKind::LiteralInteger, TokenKind::LiteralFloat => false,
            default => $operator !== TokenKind::LeftParen && $operator !== TokenKind::DoubleColon,
        };
    }

    private function parsePrint(Token $token, TokenCursor $cursor): Node
    {
        $operand = $this->parse($cursor, BindingPower::PRINT);

        return new Expr\PrintNode($operand, Span::merge($token->span, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    private function parseInclude(Token $token, TokenCursor $cursor): Node
    {
        // T_INCLUDE sits below `or`: `include 'a' or die()` includes ('a' or die())
        $operand = $this->parse($cursor, BindingPower::INCLUDE);

        return new Expr\IncludeNode(includeKind: $token->kind, expression: $operand, nodeSpan: Span::merge($token->span, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    private function parseYield(Token $token, TokenCursor $cursor): Node
    {
        if (self::isTerminator($cursor->kind())) {
            return $this->yielded(new Expr\YieldNode(key: null, value: null, isFrom: false, nodeSpan: $token->span));
        }

        $value = $this->parse($cursor, BindingPower::YIELD);
        $key   = null;

        if ($cursor->accept(TokenKind::DoubleArrow)) {
            $key   = $value;
            $value = $this->parse($cursor, BindingPower::YIELD);
        }

        // A by-reference generator yields a variable as it writes one (zend_compile_yield()).
        if ($this->writes->returnsRef) {
            $this->writes->yieldedByReference($value, $cursor);
        }

        return $this->yielded(new Expr\YieldNode(key: $key, value: $value, isFrom: false, nodeSpan: Span::merge($token->span, ($value === $this->group ? $value->extent() : $value->span()))));
    }

    private function parseYieldFrom(Token $token, TokenCursor $cursor): Node
    {
        $value = $this->parse($cursor, BindingPower::YIELD);

        return $this->yielded(new Expr\YieldNode(key: null, value: $value, isFrom: true, nodeSpan: Span::merge($token->span, ($value === $this->group ? $value->extent() : $value->span()))));
    }

    /** A yield, noted for the deprecations and the returns of the function it makes a generator. */
    private function yielded(Expr\YieldNode $node): Expr\YieldNode
    {
        $this->deprecations->noteYield($node);
        $this->writes->yielded();

        return $node;
    }

    /** $start is the `new` token's span or handle. */
    private function parseNew(Span|int $start, TokenCursor $cursor): Node
    {
        $groups = $cursor->check(TokenKind::AttributeStart) ? $this->context()->parseAttributeGroups($cursor) : [];

        // Class modifiers, then `class`: Zend's grammar takes `abstract`, `final`
        // and `readonly` before an anonymous class (anonymous_class_modifiers),
        // and refuses them as it parses.
        $offset = 0;

        while (isset(self::CLASS_MODIFIERS[$cursor->peekKind($offset)->name])) {
            ++$offset;
        }

        if ($cursor->peekKind($offset) === TokenKind::KwClass) {
            return $this->parseAnonymousClass(new: $start, cursor: $cursor, groups: $groups);
        }

        $class = $this->parseClassReference($cursor);
        $args  = [];
        $end   = $class->extent();

        if ($cursor->accept(TokenKind::LeftParen)) {
            $args = $this->closurelessArguments(cursor: $cursor, message: 'Cannot create Closure for new expression');
            $end  = $cursor->expectHandle(TokenKind::RightParen);
        } elseif (isset(self::DEREFERENCES[($cursor->kinds[$cursor->position] ?? $cursor->reread()->kind)->name])) {
            // `new A()->m()` (PHP 8.4), not `new A->m()`: without its argument list a new is no base.
            // accept() just read the token: the column, or reread(), counts no second read.
            $token = $cursor->reread();
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Unexpected '{$token->lexeme}' after new without arguments", span: $token->span);
        }

        return new Expr\NewNode(class_: $class, arguments: $args, nodeSpan: $cursor->join($start, $end));
    }

    /** @param list<AttributeGroupNode> $groups */
    private function parseAnonymousClass(Span|int $new, TokenCursor $cursor, array $groups): Node
    {
        $isReadonly = $this->parseAnonymousModifiers($cursor);
        $cursor->expectKind(TokenKind::KwClass);

        $args = [];

        if ($cursor->accept(TokenKind::LeftParen)) {
            $args = $this->closurelessArguments(cursor: $cursor, message: 'Cannot create Closure for new expression');
            $cursor->expectKind(TokenKind::RightParen);
        }

        $extends = $cursor->accept(TokenKind::KwExtends) ? $this->parseClassName($cursor) : null;
        $implements = [];

        if ($cursor->accept(TokenKind::KwImplements)) {
            do {
                $implements[] = $this->parseClassName($cursor);
            } while ($cursor->accept(TokenKind::Comma));
        }

        $outer   = $this->deprecations->enterClass('class', $this->anonymousName($extends ?? $implements[0] ?? null));
        $members = $this->context()->parseClassBody($cursor);
        $this->deprecations->leave($outer);
        $span    = $cursor->joinPrevious($new);
        $class   = new ClassNode(name: '', isAbstract: false, isFinal: false, isReadonly: $isReadonly, extends: $extends, implements: $implements, members: $members, attributeGroups: $groups, nodeSpan: $span);
        $this->php86Syntax = $this->php86Syntax || ($isReadonly && Php85CompatibilityRules::hasReadonlyClassDefault($members));

        return new Expr\NewNode(class_: $class, arguments: $args, nodeSpan: $span);
    }

    /**
     * The modifiers before an anonymous class: whether it is readonly, once
     * the first one Zend refuses is reported (ModifierRules::anonymous()),
     * as a modifier error, not a syntax error: no cascade window follows it.
     */
    private function parseAnonymousModifiers(TokenCursor $cursor): bool
    {
        $tokens = [];

        while (isset(self::CLASS_MODIFIERS[$cursor->kind()->name])) {
            $tokens[] = $cursor->consume();
        }

        $kinds = \array_map(static fn(Token $token): TokenKind => $token->kind, $tokens);
        $error = ModifierRules::anonymous($kinds);

        if ($error !== null) {
            $cursor->bag()?->error(code: DiagnosticCode::INVALID_MODIFIER, pass: PassKind::Parse, message: $error[1], span: $tokens[$error[0]]->span);
        }

        return \in_array(needle: TokenKind::KwReadonly, haystack: $kinds, strict: true);
    }

    /**
     * What Zend names an anonymous class in its messages
     * (zend_generate_anon_class_name()): its parent's name, else its first
     * interface's, else `class`, as the source resolves it, then
     * `@anonymous`; $named is that parent or interface.
     */
    private function anonymousName(?Node $named): string
    {
        return ($named instanceof Expr\NameNode ? $this->deprecations->resolveClassName($named->name()) : 'class') . '@anonymous';
    }

    /**
     * `new` operand: a class name, `(expr)`, or a variable with property,
     * array and static-property fetches — never a call (Zend: new_variable).
     */
    private function parseClassReference(TokenCursor $cursor): Node
    {
        $kind = $cursor->kind();

        if ($kind === TokenKind::LeftParen) {
            $cursor->advance();
            $open  = $cursor->previousHandle();
            $expr  = $this->parse($cursor);
            $close = $cursor->expectHandle(TokenKind::RightParen);

            // `new (FOO)` names the class the constant holds; `new FOO` the class FOO.
            return $expr->withAttribute('parenthesized', true)->withAttribute('parenthesizedSpan', $cursor->join($open, $close));
        }

        $lexeme = $cursor->rereadLexeme();

        if ($kind === TokenKind::Variable) {
            $ref = $this->parseVariable(name: $lexeme, span: $cursor->consumeSpan(), cursor: $cursor);
        } elseif (TokenClass::isNewClassName($kind)) {
            $ref = new Expr\NameNode($lexeme, $cursor->consumeSpan());
        } else {
            return $this->missingOperand(cursor: $cursor, token: $cursor->reread(), what: 'class name');
        }

        // What the reference parsed is the operand its fetches stack on.
        $operand = $this->stacked;

        while (($fetch = $this->parseClassReferenceFetch($ref, $cursor)) !== null) {
            $ref = $fetch;
            $this->stackOne($operand, $cursor);
            // Bound each intermediate reference before scanning another suffix.
            $cursor->budget?->observe($ref);
        }

        return $ref;
    }

    /**
     * The fetch on $ref in a `new` operand, null where the operand ends: a
     * class name takes `::$static` and nothing else; a variable, or a fetch,
     * also takes `->name`, `?->name` and `[offset]` (Zend: new_variable).
     */
    private function parseClassReferenceFetch(Node $ref, TokenCursor $cursor): ?Node
    {
        $next = $cursor->kind();

        if ($next === TokenKind::DoubleColon) {
            if ($cursor->peekKind(1) !== TokenKind::Variable) {
                return null;
            }

            $cursor->advance();
            $var = $cursor->consume();

            return new Expr\ClassConstAccessNode(class_: $ref, member: $var->lexeme, nodeSpan: Span::merge($ref->extent(), $var->span));
        }

        if ($ref instanceof Expr\NameNode) {
            return null;
        }

        if ($next === TokenKind::Arrow || $next === TokenKind::NullsafeArrow) {
            $cursor->advance();
            [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor, $cursor->kind());

            return new Expr\PropertyAccessNode(object: $ref, property: $name, nullSafe: $next === TokenKind::NullsafeArrow, nodeSpan: $cursor->join($ref->extent(), $nameSpan), nameExpression: $nameExpr);
        }

        if ($next !== TokenKind::LeftBracket) {
            return null;
        }

        $cursor->advance();
        $index = $cursor->check(TokenKind::RightBracket) ? null : $this->parse($cursor);

        return new Expr\ArrayAccessNode(array: $ref, index: $index, nodeSpan: Span::merge($ref->extent(), $cursor->expectSpan(TokenKind::RightBracket)));
    }

    private function parseClosure(TokenCursor $cursor, bool $isStatic, Span $start): Node
    {
        $groups = $this->statementGroups;
        $this->statementGroups = [];
        $byRef  = $cursor->accept(TokenKind::Ampersand);
        $params = $this->context()->parseParameterList($cursor);
        $uses   = [];

        if ($cursor->accept(TokenKind::KwUse)) {
            $cursor->expectKind(TokenKind::LeftParen);

            while (!$cursor->check(TokenKind::RightParen) && !$cursor->isAtEnd()) {
                $amp = $cursor->match(TokenKind::Ampersand);
                $var = $cursor->expect(TokenKind::Variable);

                if ($var->kind === TokenKind::Variable) {
                    $node   = new Expr\VariableNode($var->lexeme, $var->span);
                    $uses[] = $amp === null ? $node : new Expr\UnaryNode(operator: TokenKind::Ampersand, operand: $node, prefix: true, nodeSpan: Span::merge($amp->span, $var->span));
                }

                if (!$cursor->accept(TokenKind::Comma)) {
                    break;
                }
            }

            $cursor->expectKind(TokenKind::RightParen);
            $this->writes->checkUses(params: $params, uses: $uses, cursor: $cursor);
        }

        $returnType = $cursor->accept(TokenKind::Colon) ? $this->context()->parseTypeDeclaration($cursor) : null;

        $this->deprecations->noteReference($byRef, $returnType);

        $outer      = $this->deprecations->structor === null ? null : $this->deprecations->enterFunction(null);
        $function   = $this->writes->enterFunction($byRef);
        $body       = $this->context()->parseBlockStatement($cursor);
        $yields     = $this->writes->leaveFunction($function, $cursor);

        if ($outer !== null) {
            $this->deprecations->leave($outer);
        }

        return self::attributed(WriteContext::generator(new Expr\ClosureNode(isStatic: $isStatic, returnsRef: $byRef, params: $params, uses: $uses, returnType: $returnType, body: $body, nodeSpan: Span::merge($start, $body->span())), $yields), $groups);
    }

    private function parseArrowFunction(TokenCursor $cursor, bool $isStatic, Span $start): Node
    {
        $groups     = $this->statementGroups;
        $this->statementGroups = [];
        $byRef      = $cursor->accept(TokenKind::Ampersand);
        $params     = $this->context()->parseParameterList($cursor);
        $returnType = $cursor->accept(TokenKind::Colon) ? $this->context()->parseTypeDeclaration($cursor) : null;

        $this->deprecations->noteReference($byRef, $returnType);

        $cursor->expectKind(TokenKind::DoubleArrow);
        $outer    = $this->deprecations->structor === null ? null : $this->deprecations->enterFunction(null);
        $function = $this->writes->enterFunction($byRef);
        $body     = $this->parse($cursor);

        // An arrow function returns its body: by reference, it writes the variable.
        if ($byRef) {
            $this->writes->returnedByReference($body);
        }

        $yields = $this->writes->leaveFunction($function, $cursor);

        if ($outer !== null) {
            $this->deprecations->leave($outer);
        }

        return self::attributed(WriteContext::generator(new Expr\ArrowFunctionNode(isStatic: $isStatic, returnsRef: $byRef, params: $params, returnType: $returnType, body: $body, nodeSpan: Span::merge($start, ($body === $this->group ? $body->extent() : $body->span()))), $yields), $groups);
    }

    /**
     * $function with the groups it took from the attributed statement it
     * starts (parseAttributedStatement()), if it starts one.
     *
     * @param list<AttributeGroupNode> $groups
     */
    private static function attributed(Node $function, array $groups): Node
    {
        return $groups === [] ? $function : $function->withAttribute('attributeGroups', $groups);
    }

    private function parseMatch(Token $token, TokenCursor $cursor): Node
    {
        $cursor->expectKind(TokenKind::LeftParen);
        $subject = $this->parse($cursor);
        $cursor->expectKind(TokenKind::RightParen);
        $cursor->expectKind(TokenKind::LeftBrace);

        $arms = [];

        while (!$cursor->check(TokenKind::RightBrace) && !$cursor->isAtEnd()) {
            $armStart   = $cursor->currentHandle();
            $conditions = [];

            if (!$cursor->accept(TokenKind::KwDefault)) {
                $conditions = $this->parseMatchConditions($cursor);
            } else {
                $cursor->accept(TokenKind::Comma); // `default, => …`, as after conditions
            }

            $cursor->expectKind(TokenKind::DoubleArrow);
            $body   = $this->parse($cursor);
            $arms[] = new Expr\MatchArmNode(conditions: $conditions, body: $body, nodeSpan: $cursor->join($armStart, ($body === $this->group ? $body->extent() : $body->span())));

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        return new Expr\MatchNode(subject: $subject, arms: $arms, nodeSpan: $cursor->joinExpect($token->span, TokenKind::RightBrace));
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

        // A trailing comma leaves the cursor on the `=>`.
        while (!$cursor->check(TokenKind::DoubleArrow)) {
            $conditions[] = $this->parse($cursor);

            if (!$cursor->accept(TokenKind::Comma)) {
                break;
            }
        }

        return $conditions;
    }

    // ── Infix sub-parsers ────────────────────────────────────────────────
    //
    // $start is where the left operand starts, the parentheses of a
    // parenthesized one included: a span or a token handle.

    private function parsePipe(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $right = $this->parse($cursor, $this->rightPowers[$kind->name]);

        if ($right instanceof Expr\ArrowFunctionNode && $right->attribute('parenthesized') !== true) {
            $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: 'Arrow functions on the right hand side of |> must be parenthesized', span: $right->span());
        }

        return new Expr\BinaryNode(operator: $kind, left: $left, right: $right, nodeSpan: Span::merge($start, $right === $this->group ? $right->extent() : $right->span()));
    }

    private function parseBinary(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        if ($left instanceof Expr\BinaryNode
            && BindingPower::associativity($kind) === OperatorAssociativity::None
            && $left->attribute('parenthesized') !== true
            && BindingPower::left($left->operator()) === BindingPower::left($kind)) {
            $operator = $cursor->previous();
            $this->report(cursor: $cursor, code: DiagnosticCode::NON_ASSOCIATIVE_CHAIN, message: "Operator '{$operator->lexeme}' is non-associative and cannot be chained", span: $operator->span);
        }

        if (isset(self::SHORT_CIRCUITS[$kind->name])) {
            return $this->parseShortCircuit(kind: $kind, left: $left, cursor: $cursor, start: $start);
        }

        $right = $this->parse($cursor, $this->rightPowers[$kind->name]);

        return new Expr\BinaryNode(operator: $kind, left: $left, right: $right, nodeSpan: Span::merge($start, $right === $this->group ? $right->extent() : $right->span()));
    }

    /** `&&`, `||`, `and` or `or`, just consumed: Zend does not compile the side a constant left decides. */
    private function parseShortCircuit(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $power    = $this->rightPowers[$kind->name];
        $decision = self::SHORT_CIRCUITS[$kind->name] ?? false;

        // A chain's last operator knows the truth of the chain so far: one fold per operator.
        $truth = $left === $this->chain ? $this->chainTruth : ConstantTruth::of($left);
        $dead  = $truth === $decision;
        $right = $dead ? $this->parseDeadOperand($cursor, $power) : $this->parse($cursor, $power);
        $node  = new Expr\BinaryNode(operator: $kind, left: $left, right: $right, nodeSpan: Span::merge($start, $right === $this->group ? $right->extent() : $right->span()));

        if ($dead) {
            // Nothing on that side is compiled: the semantic passes skip it too (CompiledChildren).
            $node = $node->withAttribute('uncompiledRight', true);
        }

        $this->chain      = $node;
        $this->chainTruth = ConstantTruth::decided(operator: $kind, left: $truth, right: $right);

        return $node;
    }

    /**
     * The right side of `&&`, `||`, `and` or `or` that the constant left
     * side decides. Zend parses it and does not compile it
     * (zend_compile_short_circuiting()): syntax errors still come out,
     * compile errors and compile-time deprecations do not. Under an array
     * literal Zend compiles, its constant evaluation still visits the
     * operand and reports `[]` for reading there.
     */
    private function parseDeadOperand(TokenCursor $cursor, int $power): Node
    {
        // Outside an operand Zend does not compile, every open array literal is compiled.
        if ($this->dead === 0) {
            $this->evaluated = $this->arrayDepth > 0;
        }

        $notes = $this->writes->enterDeadCode();
        ++$this->deprecations->dead;
        ++$this->dead;

        try {
            return $this->parse($cursor, $power);
        } finally {
            --$this->dead;
            --$this->deprecations->dead;
            $this->writes->leaveDeadCode($notes, $this->evaluated);
        }
    }

    private function parseAssignment(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $writes      = $this->writes;
        $references  = false;
        $destructure = null;

        if (!self::isAssignable($left)) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: 'Cannot assign to this expression', span: $left->span());
        } elseif ($left instanceof Expr\ListNode || $left instanceof Expr\ArrayLiteralNode) {
            $destructure = $left;
            $references  = $writes->checkDestructuring(kind: $kind, list: $left, cursor: $cursor);
        } elseif (!$left instanceof Expr\VariableNode || isset(WriteTargets::SPECIAL_VARIABLES[$left->name()])) {
            // Any other variable takes every write.
            $problem = $writes->assigned($kind, $left);

            if ($problem !== null) {
                $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::INVALID_ASSIGNMENT_TARGET, message: $problem, span: $left->span());
            }
        }

        // `$a = &$b`: nud(&) yields UnaryNode(&), which only `=` to a variable takes.
        $value = $this->parse($cursor, $this->rightPowers[$kind->name]);

        if ($writes->pending !== []) {
            $writes->checkAssignedValue(kind: $kind, left: $left, value: $value, cursor: $cursor);
        }
        if ($destructure !== null) {
            $this->settleDestructuring(list: $destructure, value: $value, references: $references, cursor: $cursor);
        }

        return new Expr\AssignNode(operator: $kind, target: $left, value: $value, nodeSpan: Span::merge($start, $value === $this->group ? $value->extent() : $value->span()));
    }

    /**
     * A destructuring's value is parsed: one with a `&` element is checked,
     * and, outside any array literal, the errors the destructuring held are
     * reported (WriteContext::$held).
     */
    private function settleDestructuring(Expr\ListNode|Expr\ArrayLiteralNode $list, Node $value, bool $references, TokenCursor $cursor): void
    {
        $writes = $this->writes;
        $from   = $writes->heldFrom($list->span());

        if ($references) {
            $writes->checkReferencedValue(value: $value, from: $from, cursor: $cursor);
        }
        if ($this->arrayDepth === 0 && $writes->held !== []) {
            $writes->release($cursor, $from);
        }
    }

    private function parseCoalesce(TokenKind $kind, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $right = $this->parse($cursor, $this->rightPowers[$kind->name]);

        return new Expr\CoalesceNode(left: $left, right: $right, nodeSpan: Span::merge($start, $right === $this->group ? $right->extent() : $right->span()));
    }

    /** $question is the `?` token's span or handle. */
    private function parseTernary(Span|int $question, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $then  = null;
        $kinds = $cursor->kinds;
        $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

        if ($kind->name === 'Colon') {
            $cursor->advance();
        } else {
            $then = $this->parse($cursor);
            $cursor->expectKind(TokenKind::Colon);
        }

        // PHP 8: only pure `?:` chains may nest without parentheses.
        // Ref: wiki.php.net/rfc/ternary_associativity
        if ($left instanceof Expr\TernaryNode && $left->attribute('parenthesized') !== true) {
            $message = self::ternaryChain(inner: $left->thenBranch() !== null, outer: $then !== null);

            if ($message !== null) {
                $this->reportCompiled(cursor: $cursor, code: DiagnosticCode::TERNARY_CHAIN, message: $message, span: $cursor->spanOf($question));
            }
        }

        $else = $this->parse($cursor, $this->rightPowers['Question']);

        return new Expr\TernaryNode(condition: $left, thenBranch: $then, elseBranch: $else, nodeSpan: Span::merge($start, $else === $this->group ? $else->extent() : $else->span()));
    }

    /**
     * zend_compile_conditional(): a ternary whose condition is an
     * unparenthesized ternary, by whether each has a middle operand. Only
     * `a ?: b ?: c` is allowed, which gives one result either way.
     */
    private static function ternaryChain(bool $inner, bool $outer): ?string
    {
        return match (true) {
            $inner && $outer => 'Unparenthesized `a ? b : c ? d : e` is not supported. Use either `(a ? b : c) ? d : e` or `a ? b : (c ? d : e)`',
            $inner => 'Unparenthesized `a ? b : c ?: d` is not supported. Use either `(a ? b : c) ?: d` or `a ? b : (c ?: d)`',
            $outer => 'Unparenthesized `a ?: b ? c : d` is not supported. Use either `(a ?: b) ? c : d` or `a ?: (b ? c : d)`',
            default => null,
        };
    }

    private function parseCall(Node $callee, TokenCursor $cursor, Span $start): Node
    {
        $placeholders = $this->placeholders;
        $args         = $this->parseArgumentList($cursor, true);
        $call         = new Expr\FunctionCallNode(callee: $callee, arguments: $args, nodeSpan: $cursor->joinExpect($start, TokenKind::RightParen));

        return $this->placeholders === $placeholders ? $call : $this->partialApplication($call, $cursor);
    }

    private function parseSubscript(Node $left, TokenCursor $cursor, Span $start): Node
    {
        $kinds = $cursor->kinds;
        $kind  = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();
        $index = $kind->name === 'RightBracket' ? null : $this->parse($cursor);
        $node  = new Expr\ArrayAccessNode(array: $left, index: $index, nodeSpan: $cursor->joinExpect($start, TokenKind::RightBracket));

        if ($index === null) {
            $this->writes->noteAppend($node);
        }

        return $node;
    }

    private function parseMemberAccess(bool $nullSafe, Node $left, TokenCursor $cursor, Span $start): Node
    {
        $kinds = $cursor->kinds;
        $pos   = $cursor->position;
        $kind  = isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind();

        // parseMemberName() inline for a plain identifier, the usual name.
        if ($kind->name === 'Identifier') {
            $name     = isset($cursor->lexemes[$pos]) ? $cursor->lexemes[$pos] : $cursor->rereadTokenLexeme();
            $cursor->advance();
            $nameSpan = null;
            $nameExpr = null;
        } else {
            [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor, $kind);
        }

        $next = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

        if ($next->name === 'LeftParen') {
            $cursor->advance();
            $placeholders = $this->placeholders;
            $args         = $this->parseArgumentList($cursor, true);
            $call         = new Expr\MethodCallNode(object: $left, method: $name, arguments: $args, nullSafe: $nullSafe, nodeSpan: $cursor->joinExpect($start, TokenKind::RightParen), nameExpression: $nameExpr);

            return $this->placeholders === $placeholders ? $call : $this->partialApplication($call, $cursor);
        }

        $span = $nameSpan === null ? $cursor->joinPrevious($start) : $cursor->join($start, $nameSpan);

        return new Expr\PropertyAccessNode(object: $left, property: $name, nullSafe: $nullSafe, nodeSpan: $span, nameExpression: $nameExpr);
    }

    private function parseStaticAccess(Node $left, TokenCursor $cursor, Span $start): Node
    {
        $kinds = $cursor->kinds;
        $pos   = $cursor->position;
        $kind  = isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind();

        // parseMemberName() inline for a plain identifier, the usual name.
        if ($kind->name === 'Identifier') {
            $name     = isset($cursor->lexemes[$pos]) ? $cursor->lexemes[$pos] : $cursor->rereadTokenLexeme();
            $cursor->advance();
            $nameSpan = null;
            $nameExpr = null;
        } else {
            [$name, $nameSpan, $nameExpr] = $this->parseMemberName($cursor, $kind);
        }

        $next = isset($kinds[$cursor->position]) ? $kinds[$cursor->position] : $cursor->tokenKind();

        if ($next->name === 'LeftParen') {
            $cursor->advance();
            $placeholders = $this->placeholders;
            $args         = $this->parseArgumentList($cursor, true);
            $call         = new Expr\StaticCallNode(class_: $left, method: $name, arguments: $args, nodeSpan: $cursor->joinExpect($start, TokenKind::RightParen), nameExpression: $nameExpr);

            return $this->placeholders === $placeholders ? $call : $this->partialApplication($call, $cursor);
        }

        // Class constant, `::class`, or static property `::$prop`
        $span  = $nameSpan === null ? $cursor->joinPrevious($start) : $cursor->join($start, $nameSpan);
        $fetch = new Expr\ClassConstAccessNode(class_: $left, member: $name, nodeSpan: $span, nameExpression: $nameExpr);

        // An append in what Zend evaluates of a constant fetch is read there.
        if ($this->writes->pending !== [] || $this->writes->held !== []) {
            $this->writes->evaluateClassConstant($fetch, $cursor);
        }

        return $fetch;
    }

    /**
     * Member after `->`, `?->` or `::`: identifier (keywords included),
     * `$variable`, or `{expr}`. Dynamic names are kept as their source
     * form (`$name`) or as `{…}` with the expression in an attribute. The
     * name's span comes as a cursor handle: a call never needs it. The
     * caller has read the kind of the name's token.
     *
     * @return array{0: string, 1: Span|int, 2: ?Node}
     */
    private function parseMemberName(TokenCursor $cursor, TokenKind $kind): array
    {
        if ($kind === TokenKind::LeftBrace) {
            $open  = $cursor->consumeHandle();
            $expr = $this->parse($cursor);

            return ['{…}', $cursor->joinExpect($open, TokenKind::RightBrace), $expr];
        }

        $lexeme = $cursor->rereadLexeme();

        if ($kind === TokenKind::Variable) {
            $span = $cursor->consumeSpan();
            // A lone `$` starts a variable variable: `::$$name`, `->${expr}`.
            $node = $lexeme === '$' ? $this->parseVariable(name: $lexeme, span: $span, cursor: $cursor) : new Expr\VariableNode($lexeme, $span);

            return [$node instanceof Expr\VariableNode ? $node->name() : $lexeme, $node->span(), $node];
        }

        // An Identifier's lexeme is a label by construction.
        if ($kind === TokenKind::Identifier || TokenClass::isLabel($lexeme)) {
            return [$lexeme, $cursor->consumeHandle(), null];
        }

        $span = $cursor->rereadSpan();
        $this->report(cursor: $cursor, code: DiagnosticCode::UNEXPECTED_TOKEN, message: "Expected member name, got '{$lexeme}'", span: $span);

        return ['', $span, null];
    }

    private function parseArgument(TokenCursor $cursor, bool $allowPartial): Node
    {
        $kinds = $cursor->kinds;

        if ($kinds === null) {
            return $this->parseArgumentStreamed($cursor, $allowPartial);
        }

        $pos  = $cursor->position;
        $kind = isset($kinds[$pos]) ? $kinds[$pos] : $cursor->tokenKind();

        if ($kind->name === 'Ellipsis') {
            $cursor->advance();

            return $this->parseSpread($cursor, $allowPartial);
        }

        // Named argument `name: value` (PHP 8.0); reserved words allowed.
        if (isset($kinds[$pos + 1]) && $kinds[$pos + 1]->name === 'Colon') {
            $lexeme = $cursor->lexemes[$pos] ?? '';

            if (TokenClass::isLabel($lexeme)) {
                $start = $cursor->consumeHandle();
                $cursor->advance();
                $value = $this->parseArgumentValue($cursor, $allowPartial);

                return new Expr\NamedArgumentNode(name: $lexeme, value: $value, nodeSpan: $cursor->join($start, $value->extent()));
            }
        }

        // parseArgumentValue() inline.
        if ($allowPartial && $kind->name === 'Question') {
            ++$this->placeholders;

            return new Expr\ArgumentPlaceholderNode($cursor->consumeSpan());
        }

        return $this->parse($cursor);
    }

    private function parseArgumentStreamed(TokenCursor $cursor, bool $allowPartial): Node
    {
        $lexeme = $cursor->tokenLexeme();

        if ($cursor->accept(TokenKind::Ellipsis)) {
            return $this->parseSpread($cursor, $allowPartial);
        }

        if (TokenClass::isLabel($lexeme) && $cursor->peekKind(1) === TokenKind::Colon) {
            $start = $cursor->consumeHandle();
            $cursor->advance();
            $value = $this->parseArgumentValue($cursor, $allowPartial);

            return new Expr\NamedArgumentNode(name: $lexeme, value: $value, nodeSpan: $cursor->join($start, $value->extent()));
        }

        if ($allowPartial && $cursor->tokenKind() === TokenKind::Question) {
            ++$this->placeholders;

            return new Expr\ArgumentPlaceholderNode($cursor->consumeSpan());
        }

        return $this->parse($cursor);
    }

    /** `...` consumed: a spread argument, or the rest placeholder of a partial call. */
    private function parseSpread(TokenCursor $cursor, bool $allowPartial): Node
    {
        $start = $cursor->previousHandle();

        if ($allowPartial && self::isRestPlaceholder($cursor)) {
            ++$this->placeholders;

            return new Expr\VariadicPlaceholderNode($cursor->spanOf($start));
        }

        $operand = $this->parse($cursor);

        return new Expr\SpreadNode($operand, $cursor->join($start, ($operand === $this->group ? $operand->extent() : $operand->span())));
    }

    /**
     * `...` with no operand: the rest placeholder, which PHP 8.6 parses
     * before any argument; PartialApplicationRules reports one out of place.
     */
    private static function isRestPlaceholder(TokenCursor $cursor): bool
    {
        return $cursor->check(TokenKind::RightParen) || $cursor->check(TokenKind::Comma);
    }

    private function parseArgumentValue(TokenCursor $cursor, bool $allowPartial): Node
    {
        if ($allowPartial && ($cursor->kinds[$cursor->position] ?? $cursor->tokenKind()) === TokenKind::Question) {
            ++$this->placeholders;

            return new Expr\ArgumentPlaceholderNode($cursor->consumeSpan());
        }

        return $this->parse($cursor);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private static function isTerminator(TokenKind $kind): bool
    {
        return isset(self::TERMINATORS[$kind->name]);
    }

    /** @return array<string, int> BindingPower::right() of every kind, by name */
    private static function rightPowers(): array
    {
        $powers = [];

        foreach (TokenKind::cases() as $kind) {
            $powers[$kind->name] = BindingPower::right($kind);
        }

        return $powers;
    }

    /** @return array<string, int> BindingPower::left() of every kind, by name */
    private static function leftPowers(): array
    {
        $powers = [];

        foreach (TokenKind::cases() as $kind) {
            $powers[$kind->name] = BindingPower::left($kind);
        }

        return $powers;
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
            $node instanceof Expr\ClassConstAccessNode => \str_starts_with($node->member(), '$'),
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

    /**
     * $literal, an integer: a legacy octal one with a digit 8 or 9 (`08`,
     * `0_9`) is an error, as Zend's scanner reports it.
     */
    private function checkOctal(TokenCursor $cursor, Expr\LiteralNode $literal): Expr\LiteralNode
    {
        $value = $literal->value();

        if (\strspn($value, '0123456789_') === \strlen($value) && $value[0] === '0' && \strpbrk($value, '89') !== false) {
            $this->report(cursor: $cursor, code: DiagnosticCode::INVALID_NUMERIC_LITERAL, message: 'Invalid numeric literal', span: $literal->span());
        }

        return $literal;
    }

    /** An error Zend's compiler reports, not its parser: none in an operand it does not compile. */
    private function reportCompiled(TokenCursor $cursor, int $code, string $message, Span $span): void
    {
        if ($this->dead === 0) {
            $this->report(cursor: $cursor, code: $code, message: $message, span: $span);
        }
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
            ?? throw MissingStatementContextException::inExpressionParser();
    }
}
