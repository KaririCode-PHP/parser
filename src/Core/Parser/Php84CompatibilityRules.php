<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Rejects the PHP 8.5 constructs recognised by this parser in PHP 8.4 mode.
 *
 * Preconditions: parsed AST; this is a feature gate, not a legacy lexer.
 * Thread-safety: stateless.
 * Side effects: records syntax diagnostics; checks the shared budget.
 * Example: Php84CompatibilityRules::check(node: $ast, bag: $bag, budget: null).
 * References: PHP 8.5 migration guide.
 *
 * @internal
 */
final class Php84CompatibilityRules
{
    public static function check(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $budget?->checkpoint($node->span());
        $feature = self::feature($node);

        if ($feature !== null) {
            self::report(node: $node, bag: $bag, feature: $feature);
        }

        foreach (self::initializers($node) as $initializer) {
            if ($initializer !== null) {
                self::checkInitializer(node: $initializer, bag: $bag, budget: $budget);
            }
        }

        foreach ($node->children() as $child) {
            self::check(node: $child, bag: $bag, budget: $budget);
        }
    }

    private static function feature(Node $node): ?string
    {
        return match (true) {
            $node instanceof Expr\BinaryNode && $node->operator() === TokenKind::PipeForward => 'Pipe operator',
            $node instanceof Expr\CastNode && $node->castKind() === TokenKind::CastVoid => 'Void cast',
            $node instanceof Decl\ParamNode && $node->isFinal() => 'Final property promotion',
            $node instanceof Expr\FunctionCallNode && $node->callee()->attribute('intrinsicGlobal') === true => 'Clone argument-list syntax',
            $node instanceof ConstNode && $node->attributeGroups() !== [] => 'Attributes on constants',
            default => null,
        };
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

    private static function checkInitializer(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $budget?->checkpoint($node->span());

        if ($node instanceof Expr\ClosureNode || $node instanceof Expr\ArrowFunctionNode) {
            // PHP 8.5 takes a closure; no version takes an arrow function
            // (zend_is_allowed_in_const_expr()), which ConstantExpressionRules reports.
            if ($node instanceof Expr\ClosureNode) {
                self::report(node: $node, bag: $bag, feature: 'Closure in constant expression');
            }

            return;
        }

        if ($node instanceof Expr\CastNode && $node->castKind() !== TokenKind::CastVoid) {
            self::report(node: $node, bag: $bag, feature: 'Cast in constant expression');
        }

        if (self::isCallable($node)) {
            self::report(node: $node, bag: $bag, feature: 'First-class callable in constant expression');
        }

        foreach ($node->children() as $child) {
            self::checkInitializer(node: $child, bag: $bag, budget: $budget);
        }
    }

    private static function isCallable(Node $node): bool
    {
        if (!$node instanceof Expr\FunctionCallNode && !$node instanceof Expr\StaticCallNode && !$node instanceof Expr\MethodCallNode) {
            return false;
        }

        $args = $node->arguments();

        return count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode;
    }

    private static function report(Node $node, DiagnosticBag $bag, string $feature): void
    {
        $bag->error(code: DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, pass: PassKind::Parse, message: $feature . ' requires PHP 8.5', span: $node->span());
    }
}
