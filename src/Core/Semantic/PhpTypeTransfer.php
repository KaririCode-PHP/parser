<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Forward PHP value-type transfer for simple local assignments and guards.
 *
 * Preconditions: initially reference-free locals, no hidden writes through
 * destructors or external aliases, and a trustworthy lexical resolver.
 * Thread-safety: stateless between transfers.
 * Side effects: none; unknown effects permanently disable precise facts.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
 * use KaririCode\Parser\Core\Semantic\DataFlowSolver;
 * use KaririCode\Parser\Core\Semantic\PhpTypeTransfer;
 * use KaririCode\Parser\Core\Semantic\TypeEnvironment;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $ast = (new PhpParser())->parse('<?php $total = 990;')->ast;
 * assert($ast instanceof BlockNode);
 * $graph = ControlFlowBuilder::build($ast);
 * assert($graph !== null);
 *
 * $states = DataFlowSolver::solve($graph, new PhpTypeTransfer(), TypeEnvironment::empty());
 * $exit = $states[$graph->exit] ?? null;
 *
 * assert($exit instanceof TypeEnvironment);
 * assert($exit->typeOf('$total')->equivalent(AbstractType::of(AbstractTypeKind::Integer)));
 * ```
 *
 * References: monotone forward type analysis over a statement-level CFG.
 *
 * @implements DataFlowDomain<TypeEnvironment>
 *
 * @experimental
 */
final readonly class PhpTypeTransfer implements DataFlowDomain
{
    public function __construct(
        private PhpExpressionTypes $expressions = new PhpExpressionTypes(),
        private bool $trackLocalReferences = false,
        private PredicateRefiner $predicates = new PredicateRefiner(),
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
            return $this->predicates->refine(node: $node, input: $input, truth: $edge === FlowEdgeKind::TrueBranch);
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
}
