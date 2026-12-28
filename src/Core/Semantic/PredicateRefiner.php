<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Refines local value categories along a bounded boolean predicate.
 *
 * Preconditions: initialized simple locals, no hidden read effects; explicit
 * global native predicate identities must be available and unmodified.
 * Thread-safety: immutable configuration.
 * Side effects: none; unknown reachable effects quarantine the environment.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\PredicateRefiner;
 * use KaririCode\Parser\Core\Semantic\TypeEnvironment;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $test = (new PhpParser())->parse('<?php !\is_null($id);')->ast?->children()[0]->children()[0];
 * assert($test !== null);
 * $nullable = AbstractType::of(AbstractTypeKind::Integer, AbstractTypeKind::Null_);
 * $types = TypeEnvironment::empty()->assign('$id', $nullable);
 *
 * $refined = (new PredicateRefiner())->refine($test, $types, truth: true);
 *
 * assert($refined?->typeOf('$id')->equivalent(AbstractType::of(AbstractTypeKind::Integer)) === true);
 * ```
 *
 * References: predicate abstraction and short-circuit semantics.
 *
 * @experimental
 */
final readonly class PredicateRefiner
{
    private const int MAX_DEPTH = 8;

    public function __construct(
        private ?NominalPredicateRefinement $nominal = null,
        private ?InferredFunctionIndex $functions = null,
    ) {}

    public function withFunctions(InferredFunctionIndex $functions): self
    {
        return new self($this->nominal, $functions);
    }

    public function refine(Node $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        return $this->walk(node: $node, input: $input, truth: $truth, depth: 0);
    }

    private function walk(Node $node, TypeEnvironment $input, bool $truth, int $depth): ?TypeEnvironment
    {
        if ($input->hasUnknownAliases) {
            return $input;
        }

        if ($depth >= self::MAX_DEPTH) {
            return $input->invalidateAliases();
        }

        if ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::BoolNot) {
            return $this->walk(node: $node->operand(), input: $input, truth: !$truth, depth: $depth + 1);
        }

        if ($node->kind() === NodeKind::Instanceof) {
            return $this->instanceOf(node: $node, input: $input, truth: $truth);
        }

        if ($node instanceof Expr\BinaryNode) {
            return $this->binary(node: $node, input: $input, truth: $truth, depth: $depth);
        }

        return $this->atomic(node: $node, input: $input, truth: $truth);
    }

    private function instanceOf(Node $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        return $this->nominal === null ? $input->invalidateAliases() : $this->nominal->refine(node: $node, input: $input, truth: $truth);
    }

    private function binary(Expr\BinaryNode $node, TypeEnvironment $input, bool $truth, int $depth): ?TypeEnvironment
    {
        return match ($node->operator()) {
            TokenKind::BoolAnd, TokenKind::KwAnd => $this->logical(node: $node, input: $input, truth: $truth, depth: $depth + 1),
            TokenKind::BoolOr, TokenKind::KwOr => $this->logical(node: $node, input: $input, truth: $truth, depth: $depth + 1),
            TokenKind::Identical, TokenKind::NotIdentical => self::comparison(node: $node, input: $input, truth: $truth),
            TokenKind::KwInstanceof => $this->instanceOf(node: $node, input: $input, truth: $truth),
            default => $input->invalidateAliases(),
        };
    }

    private function logical(Expr\BinaryNode $node, TypeEnvironment $input, bool $truth, int $depth): ?TypeEnvironment
    {
        $and = $node->operator() === TokenKind::BoolAnd || $node->operator() === TokenKind::KwAnd;
        $left = $this->walk(node: $node->left(), input: $input, truth: $and, depth: $depth);
        $right = $left === null ? null : $this->walk(node: $node->right(), input: $left, truth: $truth, depth: $depth);

        if ($truth === $and) {
            return $right;
        }

        $short = $this->walk(node: $node->left(), input: $input, truth: !$and, depth: $depth);

        return $short === null ? $right : ($right === null ? $short : $short->join($right));
    }

    private function atomic(Node $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        if ($node instanceof Expr\FunctionCallNode) {
            return $this->native(node: $node, input: $input, truth: $truth);
        }

        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            // Avoid assuming objects and nonempty scalar categories are truthy.
            $excluded = $truth ? AbstractType::of(Kind::False_, Kind::Null_) : AbstractType::of(Kind::True_);

            return $input->narrow($name, PredicateConstraints::complement($excluded));
        }

        return $node instanceof Expr\LiteralNode ? self::literal(node: $node, input: $input, truth: $truth) : $input->invalidateAliases();
    }

    private static function literal(Expr\LiteralNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        $value = match ($node->literalKind()) {
            TokenKind::KwTrue => true,
            TokenKind::KwFalse, TokenKind::KwNull => false,
            default => null,
        };

        if ($value !== null && $value !== $truth) {
            return null;
        }

        return $node->literalKind() === TokenKind::LiteralEncapsedString ? $input->invalidateAliases() : $input;
    }

    private function native(Expr\FunctionCallNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        $callee = TransitiveFunctionEffects::qualifiedName($node);
        $constraint = $callee === null ? null : PredicateConstraints::native('\\' . $callee);
        $args = $node->arguments();
        $name = count($args) === 1 ? PhpExpressionTypes::localName($args[0]) : null;

        if ($constraint === null && $name !== null && !$input->typeOf($name)->isUnknown()) {
            $constraint = $this->functions?->predicateConstraint($node);
        }

        if ($constraint === null || $name === null) {
            return $input->invalidateAliases();
        }

        return $input->narrow($name, $truth ? $constraint : PredicateConstraints::complement($constraint));
    }

    private static function comparison(Expr\BinaryNode $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        $pair = self::compared($node->left(), $node->right()) ?? self::compared($node->right(), $node->left());

        if ($pair === null) {
            return $input->invalidateAliases();
        }

        [$name, $type] = $pair;
        $identical = $node->operator() === TokenKind::Identical;
        $equal = $truth === $identical;

        return $input->narrow($name, $equal ? $type : PredicateConstraints::complement($type));
    }

    /** @return array{string, AbstractType}|null */
    private static function compared(Node $variable, Node $literal): ?array
    {
        $name = PhpExpressionTypes::localName($variable);

        if ($name === null || !$literal instanceof Expr\LiteralNode) {
            return null;
        }

        $type = match ($literal->literalKind()) {
            TokenKind::KwNull => AbstractType::of(Kind::Null_),
            TokenKind::KwTrue => AbstractType::of(Kind::True_),
            TokenKind::KwFalse => AbstractType::of(Kind::False_),
            default => null,
        };

        return $type === null ? null : [$name, $type];
    }
}
