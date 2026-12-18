<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Parser\Pratt\FoldedScalar;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\Pratt\ConstantTruth;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Checks constant expressions as Zend compiles them: the kinds it allows
 * (zend_is_allowed_in_const_expr()), `new` where it allows dynamic
 * initializers and of a class it names, the PHP 8.5 closure, callable and
 * cast restrictions, and the class references it resolves while it
 * compiles.
 *
 * Preconditions: declaration initializers and attribute arguments are parsed
 * ASTs; $classScope is the owner's (a TypeDeclarationRules SCOPE_ constant),
 * SCOPE_CLASS_WITH_PARENT where Zend does not know it.
 * Thread-safety: stateless.
 * Side effects: emits compile-time diagnostics; checks the shared budget.
 * Example: ConstantExpressionRules::checkOwner($node, $classScope, $bag, $budget).
 * References: zend_compile_const_expr(), zend_compile_const_expr_new() and
 * zend_compile_const_expr_args(); PHP 8.5 closures_in_const_expr and
 * fcc_in_const_expr RFCs; zend_compile_const_expr_class_name(),
 * zend_compile_const_expr_class_const() and
 * zend_ensure_valid_class_fetch_type() (php-src 8.4–8.6). ARFA 1.3 P1:
 * reads immutable trees.
 *
 * @internal
 */
final class ConstantExpressionRules
{
    /** The unary operators of a constant expression: ZEND_AST_UNARY_OP, ZEND_AST_UNARY_PLUS and ZEND_AST_UNARY_MINUS. */
    private const array UNARY_OPERATORS = ['BoolNot' => true, 'Tilde' => true, 'Plus' => true, 'Minus' => true];

    /** The binary operators Zend's evaluation stops at: `instanceof` and `|>`, which no constant expression has. */
    private const array UNEVALUATED_BINARY = ['KwInstanceof' => true, 'PipeForward' => true];

    /** `&&` and `||`, which Zend folds on a left side that decides them (ZEND_AST_AND, ZEND_AST_OR). */
    private const array SHORT_CIRCUIT = ['BoolAnd' => true, 'KwAnd' => true, 'BoolOr' => true, 'KwOr' => true];

    /** Expressions no constant expression contains (zend_is_allowed_in_const_expr() leaves out their kinds). */
    private const array INVALID = [
        Expr\VariableNode::class => true, Expr\ArrowFunctionNode::class => true, Expr\AssignNode::class => true,
        Expr\ListNode::class => true, Expr\MatchNode::class => true, Expr\IssetNode::class => true,
        Expr\EmptyNode::class => true, Expr\EvalNode::class => true, Expr\ExitNode::class => true,
        Expr\IncludeNode::class => true, Expr\PrintNode::class => true, Expr\YieldNode::class => true,
    ];

    /**
     * Each initializer of $node as Zend compiles it (zend_const_expr_to_zval()):
     * it first evaluates what it can (zend_eval_const_expr()), and refuses a
     * class constant of `\self`, `\parent` or `\static` there, then
     * compiles what is left; a branch of `?:` or `??` the evaluation drops
     * is in neither (ConstantFolding).
     */
    public static function checkOwner(Node $node, int $classScope, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        foreach (self::initializers($node) as $value) {
            if ($value !== null && !self::reportedEvaluation(value: $value, bag: $bag)) {
                self::checkExpression(node: $value, scope: [$classScope, self::allowsDynamic($node)], bag: $bag, budget: $budget);
            }
        }
    }

    /**
     * The constant expressions $node declares: a constant's values, a
     * default, an enum case's value, an attribute's arguments.
     *
     * @return list<Node|null>
     */
    public static function initializers(Node $node): array
    {
        return match (true) {
            $node instanceof ConstNode => array_values($node->constants()),
            $node instanceof Decl\AttributeNode => $node->arguments(),
            $node instanceof Decl\ClassConstantNode, $node instanceof Decl\EnumCaseNode => [$node->value()],
            $node instanceof Decl\PropertyNode, $node instanceof Decl\ParamNode => [$node->default_()],
            default => [],
        };
    }

    private static function allowsDynamic(Node $node): bool
    {
        return $node instanceof ConstNode || $node instanceof Decl\AttributeNode || $node instanceof Decl\ParamNode;
    }

    /** @param array{int, bool} $scope the owner's class scope, and whether it allows dynamic initializers */
    private static function checkExpression(Node $node, array $scope, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $budget?->checkpoint($node->span());
        $message = self::violation($node, $scope);

        if ($message !== null) {
            self::report(node: $node, message: $message, bag: $bag);

            return;
        }

        // A closure body executes later, not while evaluating its initializer.
        // Its own nested declaration defaults are visited by the main pass.
        if ($node instanceof Expr\ClosureNode) {
            return;
        }

        foreach (self::compiledChildren($node) as $child) {
            self::checkExpression(node: $child, scope: $scope, bag: $bag, budget: $budget);
        }
    }

    /**
     * The children Zend compiles after its evaluation: not the branch it
     * drops, nor the side of `&&` or `||` a constant decides, which it folds.
     *
     * @return list<Node>
     */
    private static function compiledChildren(Node $node): array
    {
        if ($node instanceof Expr\TernaryNode || $node instanceof Expr\CoalesceNode) {
            return ConstantFolding::kept($node) ?? $node->children();
        }

        return CompiledChildren::of($node);
    }

    private static function report(Node $node, string $message, DiagnosticBag $bag): void
    {
        if (!self::hasSyntaxError($node, $bag)) {
            $bag->error(code: DiagnosticCode::INVALID_CONSTANT_EXPRESSION, pass: PassKind::TypeCheck, message: $message, span: $node->span());
        }
    }

    /**
     * Zend's evaluation of $value before it compiles it reports a class
     * constant fetched through `\self`, `\parent` or `\static`, the first
     * it meets (zend_eval_const_expr(), zend_resolve_class_name()); whether
     * it did.
     */
    private static function reportedEvaluation(Node $value, DiagnosticBag $bag): bool
    {
        $error = self::evaluationError($value);

        if ($error === null) {
            return false;
        }

        self::report(node: $error[1], message: $error[0], bag: $bag);

        return true;
    }

    /**
     * The first error of Zend's evaluation of $node: it evaluates the
     * children first, in its order, then the node. It visits no node the
     * compilation after it does not, which polls the budget.
     *
     * @return array{string, Node}|null the message and its node
     */
    private static function evaluationError(Node $node): ?array
    {
        foreach (self::evaluatedChildren($node) as $child) {
            $error = self::evaluationError($child);

            if ($error !== null) {
                return $error;
            }
        }

        $message = $node instanceof Expr\ClassConstAccessNode ? self::fetchError($node) : null;

        return $message === null ? null : [$message, $node];
    }

    /**
     * A class constant whose class Zend's evaluation resolves: a name, of a
     * constant it names with a string (not `::class`, which it resolves
     * without, nor a static property, which it does not evaluate).
     */
    private static function fetchError(Expr\ClassConstAccessNode $node): ?string
    {
        $class  = $node->class_();
        $name   = $node->nameExpression();
        $member = strtolower($node->member());

        if (!$class instanceof Expr\NameNode || $class->attribute('parenthesized') === true || $member === 'class' || str_starts_with($member, '$')) {
            return null;
        }

        return $name === null || self::parsedType($name) === Kind::String_ ? ClassNameRules::resolvedMessage($class->name()) : null;
    }

    /**
     * The children zend_eval_const_expr() evaluates, in its order: those of
     * the operators it folds, of `?:` and `??` what it keeps, an element's
     * value then its key, the class and the arguments of `new` but an
     * unpacked one, a cast's operand, an offset, a property fetch; none
     * below `instanceof`, `|>`, a call, a closure, `match` or any other node.
     * Of `?:` and `??` whose condition or left side the parser cannot fold,
     * only that: Zend may fold it (a persistent constant, arithmetic) and
     * drop a side, and this check reports nothing Zend may not.
     *
     * @return list<Node>
     */
    private static function evaluatedChildren(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\BinaryNode => isset(self::UNEVALUATED_BINARY[$node->operator()->name]) ? [] : $node->children(),
            $node instanceof Expr\UnaryNode => isset(self::UNARY_OPERATORS[$node->operator()->name]) ? $node->children() : [],
            $node instanceof Expr\TernaryNode => ConstantFolding::kept($node) ?? [$node->condition()],
            $node instanceof Expr\CoalesceNode => ConstantFolding::kept($node) ?? [$node->left()],
            $node instanceof Expr\ArrayItemNode => $node->key() === null || $node->isUnpack() ? [$node->value()] : [$node->value(), $node->key()],
            $node instanceof Expr\NewNode, $node instanceof Expr\CastNode, $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\ArrayLiteralNode,
            $node instanceof Expr\ClassConstAccessNode, $node instanceof Expr\NamedArgumentNode, $node instanceof Expr\PropertyAccessNode => $node->children(),
            default => [],
        };
    }

    private static function hasSyntaxError(Node $node, DiagnosticBag $bag): bool
    {
        $span = $node->span();

        foreach ($bag->errors() as $diagnostic) {
            if (($diagnostic->pass === PassKind::Parse || $diagnostic->pass === PassKind::Lex)
                && $diagnostic->span->startOffset <= $span->endOffset
                && $diagnostic->span->endOffset >= $span->startOffset) {
                return true;
            }
        }

        return false;
    }

    /**
     * What Zend refuses at $node as it compiles the constant expression,
     * the node before its children (zend_compile_const_expr()): a kind
     * zend_is_allowed_in_const_expr() leaves out, or the rules of an
     * allowed one.
     *
     * @param array{int, bool} $scope
     */
    private static function violation(Node $node, array $scope): ?string
    {
        return match (true) {
            $node instanceof Expr\ClosureNode => self::closureViolation($node),
            $node instanceof Expr\FunctionCallNode, $node instanceof Expr\StaticCallNode, $node instanceof Expr\MethodCallNode => self::callViolation($node),
            $node instanceof Expr\PartialApplicationNode => self::partialViolation($node),
            $node instanceof Expr\CastNode => self::castViolation($node, $scope[1]),
            $node instanceof Expr\NewNode => self::newViolation($node, $scope[1]),
            $node instanceof Expr\ClassConstAccessNode => self::classReferenceViolation(node: $node, classScope: $scope[0]),
            $node instanceof Expr\BinaryNode && \in_array(needle: $node->operator(), haystack: [TokenKind::PipeForward, TokenKind::KwInstanceof], strict: true),
            $node instanceof Expr\UnaryNode && !isset(self::UNARY_OPERATORS[$node->operator()->name]),
            isset(self::INVALID[$node::class]), self::isShellExec($node) => 'Constant expression contains invalid operations',
            default => null,
        };
    }

    /**
     * `new` (zend_compile_const_expr_new()): only where Zend allows dynamic
     * initializers, of a class it names at compile time, then without an
     * unpacked argument (zend_compile_const_expr_args()).
     */
    private static function newViolation(Expr\NewNode $node, bool $allowDynamic): ?string
    {
        if (!$allowDynamic) {
            return 'New expressions are not supported in this context';
        }

        $class = $node->class_();

        return match (true) {
            $class instanceof Decl\ClassNode => 'Cannot use anonymous class in constant expression',
            !$class instanceof Expr\NameNode || $class->attribute('parenthesized') === true => 'Cannot use dynamic class name in constant expression',
            // Zend resolves the name before it asks for `static` (zend_resolve_class_name_ast()).
            ClassNameRules::resolvedMessage($class->name()) !== null => ClassNameRules::resolvedMessage($class->name()),
            strtolower($class->name()) === 'static' => '"static" is not allowed in compile-time constants',
            default => array_any($node->arguments(), static fn(Node $argument): bool => $argument instanceof Expr\SpreadNode)
                ? 'Argument unpacking in constant expressions is not supported'
                : null,
        };
    }

    /** A backtick string runs a command, even one that embeds nothing. */
    private static function isShellExec(Node $node): bool
    {
        return $node instanceof Expr\InterpolatedStringNode && $node->interpolationKind() === InterpolationKind::ShellExec;
    }

    /**
     * `X::class` resolves while Zend compiles: X is a name, and self,
     * parent and static need the class scope they name where Zend knows
     * it (zend_ensure_valid_class_fetch_type()); static::class is refused
     * even then. A class constant cannot be fetched through static. A
     * string literal names a class too.
     */
    private static function classReferenceViolation(Expr\ClassConstAccessNode $node, int $classScope): ?string
    {
        // `A::$x` reads a static property (ZEND_AST_STATIC_PROP): no operation of a constant expression.
        if (str_starts_with($node->member(), '$')) {
            return 'Constant expression contains invalid operations';
        }

        $class = $node->class_();
        $bare = $class->attribute('parenthesized') !== true;

        // Written bare, true, false and null are names there too.
        if ($bare && $class instanceof Expr\LiteralNode) {
            return null;
        }

        $name = $bare && $class instanceof Expr\NameNode ? strtolower(substr($class->name(), ClassNameRules::prefixLength($class->name()))) : null;

        // `X::{…}` has the member `{…}`.
        if (strtolower($node->member()) !== 'class') {
            return self::constantClassError($class, $name);
        }

        return $name === null ? self::expressionClassViolation($class) : self::classNameViolation(name: $name, classScope: $classScope);
    }

    /**
     * The class of `X::C` or `X::{…}` (zend_compile_const_expr_class_const()):
     * Zend checks it before the operands below it, once its evaluation has
     * folded what it can, and a class it could not fold is dynamic.
     */
    private static function constantClassError(Node $class, ?string $name): ?string
    {
        if (!self::foldable($class)) {
            return 'Dynamic class names are not allowed in compile-time class constant references';
        }
        // zend_eval_const_expr() folds it into a value that is no string; the parser reports a literal one.
        $value = $class->attribute('parenthesized') === true && !$class instanceof Expr\LiteralNode ? FoldedScalar::name($class) : null;

        if ($value !== null && $value !== 'string') {
            return 'Illegal class name';
        }

        return $name === 'static' ? '"static::" is not allowed in compile-time constants' : null;
    }

    /**
     * Whether zend_eval_const_expr() can make a value (ZEND_AST_ZVAL) of
     * $node: a literal, a constant, or an operation it folds whose
     * operands it can fold. True where constants decide: the parser does
     * not know them all (ConstantTruth). A variable, a call, `new`, a
     * closure, a property or static property fetch and any other
     * expression stay expressions whatever the constants are.
     */
    private static function foldable(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\LiteralNode, $node instanceof Expr\NameNode => true,
            $node instanceof Expr\BinaryNode => self::foldableBinary($node),
            $node instanceof Expr\UnaryNode => isset(self::UNARY_OPERATORS[$node->operator()->name]) && self::foldable($node->operand()),
            $node instanceof Expr\TernaryNode, $node instanceof Expr\CoalesceNode => self::foldableChoice($node),
            $node instanceof Expr\ClassConstAccessNode => self::foldableFetch($node),
            $node instanceof Expr\ArrayAccessNode, $node instanceof Expr\ArrayLiteralNode, $node instanceof Expr\ArrayItemNode,
            $node instanceof Expr\CastNode => array_all($node->children(), self::foldable(...)),
            default => false,
        };
    }

    /** Both operands, or a left side that may decide `&&` or `||`. */
    private static function foldableBinary(Expr\BinaryNode $node): bool
    {
        $operator = $node->operator()->name;

        if (isset(self::UNEVALUATED_BINARY[$operator]) || !self::foldable($node->left())) {
            return false;
        }

        return self::foldable($node->right())
            || (isset(self::SHORT_CIRCUIT[$operator]) && ($node->attribute('uncompiledRight') === true || ConstantTruth::of($node->left()) === null));
    }

    /** The condition or left side, then a branch Zend may keep (ConstantFolding). */
    private static function foldableChoice(Expr\TernaryNode|Expr\CoalesceNode $node): bool
    {
        [$first, $branches] = $node instanceof Expr\TernaryNode
            ? [$node->condition(), [$node->thenBranch() ?? $node->condition(), $node->elseBranch()]]
            : [$node->left(), [$node->left()]];

        return self::foldable($first) && array_any(ConstantFolding::kept($node) ?? $branches, self::foldable(...));
    }

    /**
     * `X::C` and `X::{…}` fold on a class and a name they fold (a static
     * property's name is a variable); `X::class` (ZEND_AST_CLASS_NAME) on
     * a class Zend has as a value since it parsed it, a name or a string,
     * which it does not evaluate first.
     */
    private static function foldableFetch(Expr\ClassConstAccessNode $node): bool
    {
        $class = $node->class_();

        if (strtolower($node->member()) === 'class') {
            return ($class instanceof Expr\NameNode && $class->attribute('parenthesized') !== true) || self::parsedType($class) === Kind::String_;
        }

        return array_all($node->children(), self::foldable(...));
    }

    /** `(expression)::class`: Zend takes only what it folded into a string while it parsed. */
    private static function expressionClassViolation(Node $class): ?string
    {
        return match (self::parsedType($class)) {
            Kind::String_ => null,
            null          => '(expression)::class cannot be used in constant expressions',
            default       => 'Illegal class name',
        };
    }

    /** `self::class`, `parent::class` and `static::class`, by the scope they need. */
    private static function classNameViolation(string $name, int $classScope): ?string
    {
        return TypeDeclarationRules::scopeViolation(name: $name, classScope: $classScope)
            ?? ($name === 'static' ? 'static::class cannot be used for compile-time class name resolution' : null);
    }

    /**
     * The type of the value Zend makes of $node while it parses
     * (ZEND_AST_ZVAL): a literal, or literals joined with `.`
     * (zend_ast_create_concat_op()), a string. Null for an expression,
     * which Zend folds later or never; `declare()` takes only such a value.
     */
    public static function parsedType(Node $node): ?Kind
    {
        if ($node instanceof Expr\BinaryNode && $node->operator() === TokenKind::Concat) {
            return self::parsedType($node->left()) === null || self::parsedType($node->right()) === null ? null : Kind::String_;
        }

        return $node instanceof Expr\LiteralNode ? match ($node->literalKind()) {
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => Kind::String_,
            TokenKind::LiteralInteger                                  => Kind::Integer,
            TokenKind::LiteralFloat                                    => Kind::Float_,
            default                                                    => null,
        } : null;
    }

    private static function closureViolation(Expr\ClosureNode $node): ?string
    {
        if (!$node->isStatic()) {
            return 'Closures in constant expressions must be static';
        }

        return $node->uses() !== [] ? 'Cannot use(...) variables in constant expression' : null;
    }

    private static function callViolation(Expr\FunctionCallNode|Expr\StaticCallNode|Expr\MethodCallNode $node): ?string
    {
        $arguments = $node->arguments();

        if (count($arguments) !== 1 || !$arguments[0] instanceof Expr\VariadicPlaceholderNode) {
            return 'Constant expression contains invalid operations';
        }

        return match (true) {
            // zend_is_allowed_in_const_expr() has no method call.
            $node instanceof Expr\MethodCallNode => 'Constant expression contains invalid operations',
            $node instanceof Expr\FunctionCallNode => self::functionViolation($node),
            default => self::staticViolation($node),
        };
    }

    /**
     * zend_compile_const_expr_fcc() on a function's callable: Zend folds
     * no part of its name, so only a name or a literal is one; a number
     * is no function name.
     */
    private static function functionViolation(Expr\FunctionCallNode $node): ?string
    {
        $callee = $node->callee();
        if ($callee instanceof Expr\NameNode && $callee->attribute('parenthesized') !== true) {
            return null;
        }

        return match ($callee instanceof Expr\LiteralNode ? $callee->literalKind() : null) {
            TokenKind::LiteralString, TokenKind::LiteralEncapsedString => null,
            TokenKind::LiteralInteger, TokenKind::LiteralFloat => 'Illegal function name',
            default => 'Cannot use dynamic function name in constant expression',
        };
    }

    /**
     * A static method's callable (zend_compile_const_expr_class_reference()
     * in PHP 8.5 and 8.6): a class Zend names at compile time, resolved
     * before it asks for `static`, then a method it names.
     */
    private static function staticViolation(Expr\StaticCallNode $node): ?string
    {
        $class = $node->class_();

        if (!$class instanceof Expr\NameNode && !$class instanceof Expr\LiteralNode) {
            return 'Cannot use dynamic class name in constant expression';
        }

        if ($class instanceof Expr\NameNode && ($invalid = ClassNameRules::resolvedMessage($class->name())) !== null) {
            return $invalid;
        }

        if ($class instanceof Expr\NameNode && strtolower($class->name()) === 'static') {
            return '"static" is not allowed in compile-time constants';
        }

        return $node->nameExpression() !== null ? 'Cannot use dynamic method name in constant expression' : null;
    }

    private static function partialViolation(Expr\PartialApplicationNode $node): ?string
    {
        if ($node->member() === null) {
            return self::functionViolation(new Expr\FunctionCallNode(callee: $node->target(), arguments: [], nodeSpan: $node->span()));
        }

        if (!$node->isStatic()) {
            return 'Constant expression contains invalid operations';
        }

        return self::staticViolation(new Expr\StaticCallNode(class_: $node->target(), method: $node->member(), arguments: [], nodeSpan: $node->span(), nameExpression: $node->nameExpression()));
    }

    private static function castViolation(Expr\CastNode $node, bool $allowDynamic): ?string
    {
        return match ($node->castKind()) {
            TokenKind::CastObject => $allowDynamic ? null : 'Object casts are not supported in this context',
            TokenKind::CastVoid, TokenKind::CastUnset => 'Constant expression contains invalid operations',
            default => null,
        };
    }
}
