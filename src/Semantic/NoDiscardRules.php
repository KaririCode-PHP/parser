<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl;
use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Conservative PHP 8.5 NoDiscard declaration and direct-call checks.
 *
 * Preconditions: parsed AST; same-file unconditional functions only;
 * dynamic dispatch and runtime global fallback are not inferred.
 * Thread-safety: stateless.
 * Side effects: emits errors and warnings, with cooperative checkpoints.
 * Example: NoDiscardRules::check(ast: $ast, bag: $bag, budget: null).
 * References: RFC marking_return_value_as_important.
 */
final class NoDiscardRules
{
    public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $index = [[], new NoDiscardMethodIndex()];

        foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
            self::indexSection(nodes: $nodes, scope: new NoDiscardScope($namespace), index: $index, budget: $budget);
        }

        foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
            $scope = new NoDiscardScope($namespace);

            foreach ($nodes as $node) {
                self::import(node: $node, scope: $scope, budget: $budget);
                self::visit(node: $node, bag: $bag, budget: $budget, context: [$scope, $index[0], $index[1]]);
            }
        }
    }

    /** @return \Generator<int, array{string, list<Node>}, mixed, void> */
    private static function sections(Node $ast, ?ResourceBudget $budget): \Generator
    {
        $namespace = '';
        $nodes = [];

        foreach ($ast->children() as $child) {
            $budget?->checkpoint($child->span());

            if (!$child instanceof Decl\NamespaceNode) {
                $nodes[] = $child;

                continue;
            }

            yield [$namespace, $nodes];
            $nodes = [];
            $namespace = $child->name() ?? '';

            if ($child->attribute('bracedNamespace') === true || $child->statements() !== []) {
                yield [$namespace, $child->statements()];
                $namespace = '';
            }
        }

        yield [$namespace, $nodes];
    }

    /**
     * @param list<Node> $nodes
     * @param array{array<string, bool>, NoDiscardMethodIndex} $index
     */
    private static function indexSection(array $nodes, NoDiscardScope $scope, array &$index, ?ResourceBudget $budget): void
    {
        foreach ($nodes as $node) {
            $budget?->checkpoint($node->span());
            self::import(node: $node, scope: $scope, budget: $budget);

            if ($node instanceof Decl\FunctionNode) {
                $name = $scope->declaredFunction($node->name());
                $index[0][$name] = !isset($index[0][$name]) && self::hasAttribute(node: $node, name: 'nodiscard', scope: $scope);
            } elseif ($node instanceof Decl\ClassNode) {
                $index[1]->register(node: $node, scope: $scope, budget: $budget);
            }
        }
    }

    private static function import(Node $node, NoDiscardScope $scope, ?ResourceBudget $budget): void
    {
        if ($node instanceof Decl\UseNode) {
            $scope->import($node);
        } elseif ($node instanceof UseGroupNode) {
            foreach ($node->uses() as $use) {
                $budget?->checkpoint($use->span());
                $scope->import($use);
            }
        }
    }

    /** @param array{NoDiscardScope, array<string, bool>, NoDiscardMethodIndex} $context */
    private static function visit(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        [$scope] = $context;
        $budget?->checkpoint($node->span());

        if (self::hasAttribute(node: $node, name: 'nodiscard', scope: $scope)) {
            $message = self::violation(node: $node, scope: $scope);

            if ($message !== null) {
                $bag->error(code: DiagnosticCode::INVALID_NO_DISCARD, pass: PassKind::TypeCheck, message: $message, span: $node->span());
            }
        }

        if ($node instanceof ExpressionStmtNode) {
            self::checkDiscard(node: $node->expression(), bag: $bag, context: $context, budget: $budget);
        }

        foreach ($node->children() as $child) {
            self::visit(node: $child, bag: $bag, budget: $budget, context: $context);
        }
    }

    public static function hasAttribute(Node $node, string $name, NoDiscardScope $scope): bool
    {
        foreach (self::groups($node) as $group) {
            foreach ($group->attributes() as $attribute) {
                if ($scope->attributeName($attribute->name()) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<Decl\AttributeGroupNode> */
    private static function groups(Node $node): array
    {
        if ($node instanceof Decl\FunctionNode || $node instanceof Decl\MethodNode) {
            return $node->attributeGroups();
        }

        return $node->syntaxAttributeGroups();
    }

    public static function violation(Node $node, NoDiscardScope $scope): ?string
    {
        if ($node instanceof Decl\PropertyHookNode) {
            return self::hasAttribute(node: $node, name: 'delayedtargetvalidation', scope: $scope)
                ? null : 'NoDiscard is not supported for property hooks';
        }

        if ($node instanceof Decl\MethodNode && in_array(needle: strtolower($node->name()), haystack: ['__construct', '__destruct', '__clone'], strict: true)) {
            return 'NoDiscard requires a return value';
        }

        return self::hasVoidReturn($node) ? 'NoDiscard requires a return value' : null;
    }

    private static function hasVoidReturn(Node $node): bool
    {
        if (!$node instanceof Decl\FunctionNode && !$node instanceof Decl\MethodNode && !$node instanceof Expr\ClosureNode && !$node instanceof Expr\ArrowFunctionNode) {
            return false;
        }

        $type = $node->returnType();

        return $type instanceof Decl\TypeNode && in_array(needle: strtolower($type->name()), haystack: ['void', 'never'], strict: true);
    }

    /** @param array{NoDiscardScope, array<string, bool>, NoDiscardMethodIndex} $context */
    private static function checkDiscard(Node $node, DiagnosticBag $bag, array $context, ?ResourceBudget $budget): void
    {
        [$scope, $functions, $methods] = $context;
        if ($node instanceof Expr\StaticCallNode || $node instanceof Expr\MethodCallNode) {
            $name = self::methodTarget(node: $node, scope: $scope, methods: $methods, budget: $budget);

            if ($name !== null) {
                self::warnDiscard(node: $node, bag: $bag, name: $name);
            }

            return;
        }

        if (!$node instanceof Expr\FunctionCallNode || !$node->callee() instanceof Expr\NameNode) {
            return;
        }

        $callee = $node->callee();
        $args = $node->arguments();

        if ($callee->attribute('parenthesized') === true || (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode)) {
            return;
        }

        $name = $scope->functionName($callee->name());

        if ($functions[$name] ?? false) {
            self::warnDiscard(node: $node, bag: $bag, name: $name);
        }
    }

    private static function methodTarget(Expr\StaticCallNode|Expr\MethodCallNode $node, NoDiscardScope $scope, NoDiscardMethodIndex $methods, ?ResourceBudget $budget): ?string
    {
        $args = $node->arguments();

        if ($node->nameExpression() !== null || (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode)) {
            return null;
        }

        $static = $node instanceof Expr\StaticCallNode;
        $receiver = $node instanceof Expr\StaticCallNode ? $node->class_() : $node->object();
        $class = $receiver instanceof Expr\NewNode && !$static ? $receiver->class_() : ($static ? $receiver : null);

        if (!$class instanceof Expr\NameNode || in_array(needle: strtolower($class->name()), haystack: ['self', 'parent', 'static'], strict: true)) {
            return null;
        }

        $name = $scope->attributeName($class->name());

        return $methods->requiresResult(class: $name, method: $node->method(), static: $static, budget: $budget)
            ? $name . '::' . strtolower($node->method()) : null;
    }

    private static function warnDiscard(Node $node, DiagnosticBag $bag, string $name): void
    {
        $bag->warning(code: DiagnosticCode::DISCARDED_RETURN_VALUE, pass: PassKind::TypeCheck, message: 'The return value of ' . $name . '() is expected to be consumed', span: $node->span());
    }
}
