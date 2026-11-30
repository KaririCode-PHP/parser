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
 * Preconditions: initially reference-free locals, no hidden writes through
 * destructors or external aliases, and a trustworthy lexical resolver.
 * Thread-safety: stateless between transfers.
 * Side effects: none; unknown effects permanently disable precise facts.
 * Example: DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state).
 * References: monotone forward type analysis over a statement-level CFG.
 *
 * @implements DataFlowDomain<TypeEnvironment>
 */
final readonly class PhpTypeTransfer implements DataFlowDomain
{
    public function __construct(
        private PhpExpressionTypes $expressions = new PhpExpressionTypes(),
        private bool $trackLocalReferences = false,
    ) {}

    #[\Override]
    public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
    {
        if ($input->hasUnknownAliases) {
            return $input;
        }

        if (self::hasUnknownEdgeEffects($edge)) {
            return $input->invalidateAliases();
        }

        if ($node === null || self::preservesState($node, $edge)) {
            return $input;
        }

        if ($edge === FlowEdgeKind::TrueBranch || $edge === FlowEdgeKind::FalseBranch) {
            return $this->condition(node: $node, input: $input, truth: $edge === FlowEdgeKind::TrueBranch);
        }

        return $this->statement($node, $input);
    }

    private static function hasUnknownEdgeEffects(FlowEdgeKind $edge): bool
    {
        return match ($edge) {
            FlowEdgeKind::Exception, FlowEdgeKind::CatchMatch,
            FlowEdgeKind::Iterate, FlowEdgeKind::Exhausted,
            FlowEdgeKind::CaseMatch, FlowEdgeKind::CaseMiss => true,
            default => false,
        };
    }

    private static function preservesState(Node $node, FlowEdgeKind $edge): bool
    {
        return $node instanceof Stmt\NopNode || match ($edge) {
            FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss,
            FlowEdgeKind::Break_, FlowEdgeKind::Continue_ => true,
            default => false,
        };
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
        if ($this->trackLocalReferences && $node instanceof Stmt\UnsetNode) {
            return self::detachLocals($node, $input);
        }

        $expression = $node instanceof Stmt\ExpressionStmtNode ? $node->expression() : $node;

        if ($expression instanceof Expr\AssignNode && $expression->operator() === TokenKind::Assign) {
            return $this->assign($expression, $input);
        }

        return self::pure($expression) ? $input : $input->invalidateAliases();
    }

    private function assign(Expr\AssignNode $node, TypeEnvironment $input): TypeEnvironment
    {
        $target = PhpExpressionTypes::localName($node->target());

        if ($target === null) {
            return $input->invalidateAliases();
        }

        $value = $node->value();
        if ($this->trackLocalReferences && $value instanceof Expr\UnaryNode && $value->operator() === TokenKind::Ampersand) {
            return self::bindLocalReference(target: $target, value: $value, input: $input);
        }

        $type = $this->expressions->evaluate($value, $input);

        if (self::pure($value)) {
            return $input->assign($target, $type);
        }

        if (self::isolatedConstruction($value)) {
            return $input->withoutFacts()->assign($target, $type);
        }

        return $input->invalidateAliases();
    }

    private static function bindLocalReference(string $target, Expr\UnaryNode $value, TypeEnvironment $input): TypeEnvironment
    {
        $source = PhpExpressionTypes::localName($value->operand());

        return $source === null ? $input->invalidateAliases() : $input->bindReference($target, $source);
    }

    private static function detachLocals(Stmt\UnsetNode $node, TypeEnvironment $input): TypeEnvironment
    {
        foreach ($node->variables() as $variable) {
            $name = PhpExpressionTypes::localName($variable);

            if ($name === null) {
                return $input->invalidateAliases();
            }

            $input = $input->detachReference($name);
        }

        return $input;
    }

    private static function isolatedConstruction(Node $node): bool
    {
        if (!$node instanceof Expr\NewNode || $node->arguments() !== []) {
            return false;
        }

        $class = $node->class_();

        return $class instanceof Expr\NameNode && $class->attribute('parenthesized') !== true
            || PhpExpressionTypes::localName($class) !== null;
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

        return self::pure($node) ? $input : $input->invalidateAliases();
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

        return self::pure($node) ? $input : $input->invalidateAliases();
    }

    private static function nullGuard(Expr\BinaryNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        if (!in_array(needle: $node->operator(), haystack: [TokenKind::Identical, TokenKind::NotIdentical], strict: true)) {
            return $input->invalidateAliases();
        }

        $name = self::comparedVariable($node->left(), $node->right())
            ?? self::comparedVariable($node->right(), $node->left());

        if ($name === null) {
            return $input->invalidateAliases();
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
