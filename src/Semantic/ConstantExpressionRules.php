<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ConstNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Checks PHP 8.5 constant-expression closure, callable and cast restrictions.
 *
 * Preconditions: declaration initializers and attribute arguments are parsed ASTs.
 * Thread-safety: stateless.
 * Side effects: emits compile-time diagnostics; checks the shared budget.
 * Example: ConstantExpressionRules::checkOwner($node, $bag, $budget).
 * References: PHP 8.5 zend_compile_const_expr, closures_in_const_expr and
 * fcc_in_const_expr RFCs. ARFA 1.3 P1: reads immutable trees.
 *
 * @internal
 */
final class ConstantExpressionRules
{
    public static function checkOwner(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        foreach (self::initializers($node) as $value) {
            if ($value !== null) {
                self::checkExpression(node: $value, bag: $bag, budget: $budget, allowDynamic: self::allowsDynamic($node));
            }
        }
    }

    /** @return list<Node|null> */
    private static function initializers(Node $node): array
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

    private static function checkExpression(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, bool $allowDynamic): void
    {
        $budget?->checkpoint($node->span());
        $message = self::violation($node, $allowDynamic);

        if ($message !== null) {
            if (!self::hasSyntaxError($node, $bag)) {
                $bag->error(code: DiagnosticCode::INVALID_CONSTANT_EXPRESSION, pass: PassKind::TypeCheck, message: $message, span: $node->span());
            }

            return;
        }

        // A closure body executes later, not while evaluating its initializer.
        // Its own nested declaration defaults are visited by the main pass.
        if ($node instanceof Expr\ClosureNode) {
            return;
        }

        foreach ($node->children() as $child) {
            self::checkExpression(node: $child, bag: $bag, budget: $budget, allowDynamic: $allowDynamic);
        }
    }

    private static function hasSyntaxError(Node $node, DiagnosticBag $bag): bool
    {
        $span = $node->span();

        foreach ($bag->errors() as $diagnostic) {
            if (($diagnostic->pass === PassKind::Parse || $diagnostic->pass === PassKind::Lex)
                && $diagnostic->span->start->offset <= $span->end->offset
                && $diagnostic->span->end->offset >= $span->start->offset) {
                return true;
            }
        }

        return false;
    }

    private static function violation(Node $node, bool $allowDynamic): ?string
    {
        return match (true) {
            $node instanceof Expr\ClosureNode => self::closureViolation($node),
            $node instanceof Expr\ArrowFunctionNode => 'Arrow functions are not supported in constant expressions',
            $node instanceof Expr\FunctionCallNode, $node instanceof Expr\StaticCallNode, $node instanceof Expr\MethodCallNode => self::callViolation($node),
            $node instanceof Expr\PartialApplicationNode => self::partialViolation($node),
            $node instanceof Expr\CastNode => self::castViolation($node, $allowDynamic),
            $node instanceof Expr\BinaryNode && $node->operator() === TokenKind::PipeForward => 'Constant expression contains invalid operations',
            $node instanceof Expr\VariableNode => 'Constant expression contains invalid operations',
            default => null,
        };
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
            $node instanceof Expr\MethodCallNode => 'Instance method callables are not supported in constant expressions',
            $node instanceof Expr\FunctionCallNode => self::functionViolation($node),
            default => self::staticViolation($node),
        };
    }

    private static function functionViolation(Expr\FunctionCallNode $node): ?string
    {
        // Literal string callees can be resolved by Zend; dynamic expressions cannot.
        $callee = $node->callee();
        if ($callee instanceof Expr\NameNode && $callee->attribute('parenthesized') !== true) {
            return null;
        }

        if ($callee instanceof Expr\LiteralNode && $callee->literalKind() === TokenKind::LiteralString) {
            return null;
        }

        return 'Cannot use dynamic function name in constant expression';
    }

    private static function staticViolation(Expr\StaticCallNode $node): ?string
    {
        $class = $node->class_();

        if (!$class instanceof Expr\NameNode && !$class instanceof Expr\LiteralNode) {
            return 'Cannot use dynamic class name in constant expression';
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
            return 'Instance method callables are not supported in constant expressions';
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
