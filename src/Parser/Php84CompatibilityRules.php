<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ConstNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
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

    /**
     * Run the original 8.4 checks, while conservatively detecting whether the
     * following 8.5 compatibility traversal can report anything.
     *
     * Only for unbudgeted internal parser calls. A positive admission flag
     * always replays the entire original 8.5 pass after the 8.4 diagnostics.
     * Keep the candidate predicates in sync with Php85CompatibilityRules.
     */
    public static function checkAndDetect85(Node $node, DiagnosticBag $bag): bool
    {
        $needs85 = false;
        self::scanFor84(node: $node, bag: $bag, needs85: $needs85);

        return $needs85;
    }

    private static function scanFor84(Node $node, DiagnosticBag $bag, bool &$needs85): void
    {
        $feature = self::feature($node);
        if ($feature !== null) {
            self::report(node: $node, bag: $bag, feature: $feature);
        }

        foreach (self::initializers($node) as $initializer) {
            if ($initializer !== null) {
                self::checkInitializer(node: $initializer, bag: $bag, budget: null);
            }
        }

        // The class predicate is deliberately conservative: a readonly
        // class may contain an implicitly readonly property with a default.
        if (!$needs85 && self::mayRequire85($node)) {
            $needs85 = true;
        }

        foreach ($node->children() as $child) {
            self::scanFor84(node: $child, bag: $bag, needs85: $needs85);
        }
    }

    private static function mayRequire85(Node $node): bool
    {
        return $node instanceof Expr\PartialApplicationNode
            || $node instanceof Expr\VariadicPlaceholderNode
            || ($node instanceof Decl\PropertyNode && $node->isReadonly() && $node->default_() !== null)
            || ($node instanceof Decl\ClassNode && $node->isReadonly());
    }

    private static function feature(Node $node): ?string
    {
        return match (true) {
            $node instanceof Expr\BinaryNode && $node->operator() === TokenKind::PipeForward => 'Pipe operator',
            $node instanceof Expr\CastNode && $node->castKind() === TokenKind::CastVoid => 'Void cast',
            $node instanceof Decl\ParamNode && $node->isFinal() => 'Final property promotion',
            $node instanceof Expr\FunctionCallNode && $node->callee()->attribute('intrinsicGlobal') === true => 'Clone argument-list syntax',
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
            self::report(node: $node, bag: $bag, feature: 'Closure in constant expression');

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
