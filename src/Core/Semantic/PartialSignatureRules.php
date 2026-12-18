<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Reports provable signature mismatches on direct PHP 8.6 partial applications.
 * Preconditions: only uniquely resolved unconditional same-file functions and methods.
 * Thread-safety: stateless; signature indexes are local to the pass.
 * Side effects: emits warnings (runtime errors, not syntax errors).
 * Example: PartialSignatureRules::check($ast, $bag, $budget).
 * References: Zend 8.6 partial application runtime differential.
 *
 * @internal
 */
final class PartialSignatureRules
{
    public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void
    {
        $index = [];
        $methods = new PartialMethodSignatures();
        foreach (self::scopedNodes($ast, $budget) as [$node, $scope]) {
            if ($node instanceof Decl\FunctionNode) {
                $name = $scope->declaredFunction($node->name());
                $index[$name] = array_key_exists($name, $index) ? null : [$scope->declaredName($node->name()), $node];
            } elseif ($node instanceof Decl\ClassNode) {
                $methods->register(class: $node, scope: $scope, budget: $budget);
            }
        }

        foreach (self::scopedNodes($ast, $budget) as [$node, $scope]) {
            self::visit(node: $node, bag: $bag, budget: $budget, context: [$scope, $index, $methods]);
        }
    }

    /** @return \Generator<int, array{Node, NoDiscardScope}> */
    private static function scopedNodes(Node $ast, ?ResourceBudget $budget): \Generator
    {
        $scope = new NoDiscardScope('');
        foreach ($ast->children() as $node) {
            $budget?->checkpoint($node->span());
            if ($node instanceof Decl\NamespaceNode) {
                $scope = new NoDiscardScope($node->name() ?? '');
                if ($node->attribute('bracedNamespace') === true || $node->statements() !== []) {
                    yield from self::section(nodes: $node->statements(), scope: $scope, budget: $budget);
                    $scope = new NoDiscardScope('');
                }
            } else {
                self::import(node: $node, scope: $scope, budget: $budget);
                yield [$node, $scope];
            }
        }
    }

    /** @param list<Node> $nodes
     * @return \Generator<int, array{Node, NoDiscardScope}>
     */
    private static function section(array $nodes, NoDiscardScope $scope, ?ResourceBudget $budget): \Generator
    {
        foreach ($nodes as $node) {
            $budget?->checkpoint($node->span());
            self::import(node: $node, scope: $scope, budget: $budget);
            yield [$node, $scope];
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

    /** @param array{NoDiscardScope, array<string, array{string, Decl\FunctionNode}|null>, PartialMethodSignatures} $context */
    private static function visit(Node $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        $pending = [$node];
        while ($pending !== []) {
            $current = array_pop($pending);
            $budget?->checkpoint($current->span());
            if ($current instanceof Expr\PartialApplicationNode) {
                self::checkCall(node: $current, bag: $bag, budget: $budget, context: $context);
            }
            foreach (CompiledChildren::of($current) as $child) {
                $pending[] = $child;
            }
        }
    }

    /** @param array{NoDiscardScope, array<string, array{string, Decl\FunctionNode}|null>, PartialMethodSignatures} $context */
    private static function checkCall(Expr\PartialApplicationNode $node, DiagnosticBag $bag, ?ResourceBudget $budget, array $context): void
    {
        [$scope, $index, $methods] = $context;
        $resolved = $node->member() === null
            ? self::functionTarget(node: $node, scope: $scope, index: $index)
            : $methods->resolve(node: $node, scope: $scope, budget: $budget);
        if ($resolved === null) {
            return;
        }
        [$name, $declaration] = $resolved;
        $message = PartialSignatureLayout::violation(params: $declaration->params(), arguments: $node->arguments(), budget: $budget);
        if ($message !== null) {
            $bag->warning(code: DiagnosticCode::TYPE_MISMATCH, pass: PassKind::TypeCheck, message: 'Partial application of ' . $name . '(): ' . $message, span: $node->span());
        }
    }

    /** @param array<string, array{string, Decl\FunctionNode}|null> $index
     * @return array{string, Decl\FunctionNode}|null
     */
    private static function functionTarget(Expr\PartialApplicationNode $node, NoDiscardScope $scope, array $index): ?array
    {
        $target = $node->target();
        if (!$target instanceof Expr\NameNode || $target->attribute('parenthesized') === true) {
            return null;
        }

        return $index[$scope->functionName($target->name())] ?? null;
    }
}
