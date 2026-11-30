<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt;
use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Forward PHP value-type transfer for simple local assignments and guards.
 *
 * Preconditions: reference-free locals, no hidden writes through destructors
 * or aliases, and a lexical resolver that returns only known runtime names.
 * Thread-safety: stateless between transfers.
 * Side effects: none; unknown effects discard the tracked environment.
 * Example: DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state).
 * References: monotone forward type analysis over a statement-level CFG.
 *
 * @implements DataFlowDomain<TypeEnvironment>
 */
final readonly class PhpTypeTransfer implements DataFlowDomain
{
    public function __construct(private PhpExpressionTypes $expressions = new PhpExpressionTypes()) {}

    #[\Override]
    public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
    {
        if ($edge === FlowEdgeKind::Exception || $edge === FlowEdgeKind::CatchMatch) {
            return TypeEnvironment::empty();
        }

        if ($node === null || $node instanceof Stmt\NopNode || $edge === FlowEdgeKind::FinallyEnter || $edge === FlowEdgeKind::CatchMiss) {
            return $input;
        }

        if ($edge === FlowEdgeKind::TrueBranch || $edge === FlowEdgeKind::FalseBranch) {
            return $this->condition(node: $node, input: $input, truth: $edge === FlowEdgeKind::TrueBranch);
        }

        return $this->statement($node, $input);
    }

    #[\Override]
    public function join(object $left, object $right): object
    {
        return $left->join($right);
    }

    #[\Override]
    public function equivalent(object $left, object $right): bool
    {
        return $left->equivalent($right);
    }

    private function statement(Node $node, TypeEnvironment $input): TypeEnvironment
    {
        $expression = $node instanceof Stmt\ExpressionStmtNode ? $node->expression() : $node;

        if ($expression instanceof Expr\AssignNode && $expression->operator() === TokenKind::Assign) {
            return $this->assign($expression, $input);
        }

        return self::pure($expression) ? $input : TypeEnvironment::empty();
    }

    private function assign(Expr\AssignNode $node, TypeEnvironment $input): TypeEnvironment
    {
        $target = PhpExpressionTypes::localName($node->target());

        if ($target === null) {
            return TypeEnvironment::empty();
        }

        $value = $node->value();
        $type = $this->expressions->evaluate($value, $input);
        $base = self::pure($value) ? $input : TypeEnvironment::empty();

        return $base->assign($target, $type);
    }

    private static function pure(Node $node): bool
    {
        return $node instanceof Expr\LiteralNode && $node->literalKind() !== TokenKind::LiteralEncapsedString
            || PhpExpressionTypes::localName($node) !== null;
    }

    private function condition(Node $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        if ($node instanceof Expr\BinaryNode) {
            return self::nullGuard(node: $node, input: $input, truth: $truth);
        }

        if ($node instanceof Expr\LiteralNode) {
            return self::literalGuard(node: $node, input: $input, truth: $truth);
        }

        return self::pure($node) ? $input : TypeEnvironment::empty();
    }

    private static function literalGuard(Expr\LiteralNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        $value = match ($node->literalKind()) {
            TokenKind::KwTrue => true,
            TokenKind::KwFalse, TokenKind::KwNull => false,
            default => null,
        };

        if ($value !== null && $truth !== $value) {
            return null;
        }

        return self::pure($node) ? $input : TypeEnvironment::empty();
    }

    private static function nullGuard(Expr\BinaryNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        if (!in_array(needle: $node->operator(), haystack: [TokenKind::Identical, TokenKind::NotIdentical], strict: true)) {
            return TypeEnvironment::empty();
        }

        $name = self::comparedVariable($node->left(), $node->right())
            ?? self::comparedVariable($node->right(), $node->left());

        if ($name === null) {
            return TypeEnvironment::empty();
        }

        $equal = $truth === ($node->operator() === TokenKind::Identical);
        $constraint = $equal ? AbstractType::of(Kind::Null_) : self::nonNull();

        return $input->narrow($name, $constraint);
    }

    private static function comparedVariable(Node $variable, Node $literal): ?string
    {
        return $literal instanceof Expr\LiteralNode && $literal->literalKind() === TokenKind::KwNull
            ? PhpExpressionTypes::localName($variable) : null;
    }

    private static function nonNull(): AbstractType
    {
        return AbstractType::of(...array_filter(Kind::cases(), static fn(Kind $kind): bool => $kind !== Kind::Null_));
    }
}
