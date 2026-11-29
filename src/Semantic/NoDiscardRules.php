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
 * Preconditions: parsed AST; no external symbol or type resolution.
 * Thread-safety: stateless.
 * Side effects: emits errors and warnings, with cooperative checkpoints.
 * Example: NoDiscardRules::check(ast: $ast, bag: $bag, budget: null).
 * References: RFC marking_return_value_as_important.
 */
final class NoDiscardRules
{
    public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $global = self::isUnambiguousGlobal($ast);
        $functions = self::functions(ast: $ast, global: $global, budget: $budget);
        self::visit(node: $ast, bag: $bag, budget: $budget, context: [$global, $functions]);
    }

    private static function isUnambiguousGlobal(Node $ast): bool
    {
        foreach ($ast->children() as $child) {
            if ($child instanceof Decl\NamespaceNode || $child instanceof Decl\UseNode || $child instanceof UseGroupNode) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, bool> */
    private static function functions(Node $ast, bool $global, ?ResourceBudget $budget): array
    {
        $functions = [];

        if (!$global) {
            return $functions;
        }

        foreach ($ast->children() as $child) {
            $budget?->checkpoint($child->span());

            if ($child instanceof Decl\FunctionNode) {
                $name = strtolower($child->name());
                $functions[$name] = !isset($functions[$name]) && self::hasAttribute(node: $child, name: 'nodiscard', global: true);
            }
        }

        return $functions;
    }

    /** @param array{bool, array<string, bool>} $context */
    private static function visit(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        [$global, $functions] = $context;
        $budget?->checkpoint($node->span());

        if (self::hasAttribute(node: $node, name: 'nodiscard', global: $global)) {
            $message = self::violation(node: $node, global: $global);

            if ($message !== null) {
                $bag->error(code: DiagnosticCode::INVALID_NO_DISCARD, pass: PassKind::TypeCheck, message: $message, span: $node->span());
            }
        }

        if ($node instanceof ExpressionStmtNode) {
            self::checkDiscard(node: $node->expression(), bag: $bag, functions: $functions);
        }

        foreach ($node->children() as $child) {
            self::visit(node: $child, bag: $bag, budget: $budget, context: $context);
        }
    }

    private static function hasAttribute(Node $node, string $name, bool $global): bool
    {
        foreach (self::groups($node) as $group) {
            foreach ($group->attributes() as $attribute) {
                $actual = strtolower($attribute->name());

                if ($actual === '\\' . $name || ($global && $actual === $name)) {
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

        $groups = $node->attribute('attributeGroups');

        if (!is_array($groups)) {
            return [];
        }

        $result = [];
        /** @var mixed $group */
        foreach ($groups as $group) {
            if ($group instanceof Decl\AttributeGroupNode) {
                $result[] = $group;
            }
        }

        return $result;
    }

    private static function violation(Node $node, bool $global): ?string
    {
        if ($node instanceof Decl\PropertyHookNode) {
            return self::hasAttribute(node: $node, name: 'delayedtargetvalidation', global: $global)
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

    /** @param array<string, bool> $functions */
    private static function checkDiscard(Node $node, DiagnosticBag $bag, array $functions): void
    {
        if (!$node instanceof Expr\FunctionCallNode || !$node->callee() instanceof Expr\NameNode) {
            return;
        }

        $callee = $node->callee();
        $args = $node->arguments();

        if ($callee->attribute('parenthesized') === true || (count($args) === 1 && $args[0] instanceof Expr\VariadicPlaceholderNode)) {
            return;
        }

        $name = strtolower(ltrim($callee->name(), '\\'));

        if ($functions[$name] ?? false) {
            $bag->warning(code: DiagnosticCode::DISCARDED_RETURN_VALUE, pass: PassKind::TypeCheck, message: 'The return value of ' . $name . '() is expected to be consumed', span: $node->span());
        }
    }
}
