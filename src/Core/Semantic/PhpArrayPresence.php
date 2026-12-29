<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Edge-local presence constraints for bounded, closed PHP array shapes.
 *
 * Preconditions: exact literal offsets, native function identity certified,
 * known array parents and no hidden callbacks or unmodelled alias effects.
 * Thread-safety: immutable.
 * Side effects: none; unsupported operands conservatively invalidate.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapTransferPolicy;
 * use KaririCode\Parser\Core\Semantic\PhpArrayPresence;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 *
 * $test = (new PhpParser())->parse('<?php !isset($items[1]);')->ast?->children()[0]->children()[0];
 * assert($test !== null);
 *
 * $presence = new PhpArrayPresence(new PhpArrayValues(), new HeapTransferPolicy());
 *
 * assert($presence->recognizes($test));
 * // nothing is known about $items, so refining it gives up on the whole state
 * assert($presence->refine($test, HeapFlowState::empty(), truth: true)?->isInvalidated() === true);
 * ```
 *
 * References: PHP isset, empty and array_key_exists semantics.
 *
 * @experimental
 */
final readonly class PhpArrayPresence
{
    public function __construct(
        private PhpArrayValues $values,
        private HeapTransferPolicy $policy,
    ) {}

    public function recognizes(Node $node): bool
    {
        if ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::BoolNot) {
            $node = $node->operand();
        }

        return $node instanceof Expr\IssetNode || $node instanceof Expr\EmptyNode
            || ($node instanceof Expr\FunctionCallNode && $this->policy->nativeArrayKeyExists($node));
    }

    public function refine(Node $node, HeapFlowState $input, bool $truth): ?HeapFlowState
    {
        if ($node instanceof Expr\UnaryNode && $node->operator() === TokenKind::BoolNot) {
            $node = $node->operand();
            $truth = !$truth;
        }

        $access = $this->access($node, $input);

        if ($access === null) {
            return $input->invalidate();
        }

        [$name, $path] = $access;
        $snapshot = $input->arrays->valueOf($name);

        if ($snapshot === null || !$input->types->typeOf($name)->equivalent(AbstractType::of(Kind::Array_))
            || !self::knownParents($snapshot, $path)) {
            return $input->invalidate();
        }

        if ($snapshot->hasReferences() || count($input->types->aliasRelations()->affectedByWrite($name)) !== 1) {
            return $input;
        }

        [$constraint, $allowAbsent] = self::constraint($node, $truth);
        $refined = $snapshot->refinePath(path: $path, constraint: $constraint, allowAbsent: $allowAbsent);

        return $refined === null ? null : $input->withRefinedArray($name, $refined);
    }

    /** @return array{string, non-empty-list<int|string>}|null */
    private function access(Node $node, HeapFlowState $input): ?array
    {
        if ($node instanceof Expr\FunctionCallNode) {
            return $this->keyExistsAccess($node, $input);
        }

        $operand = match (true) {
            $node instanceof Expr\IssetNode => count($node->variables()) === 1 ? $node->variables()[0] : null,
            $node instanceof Expr\EmptyNode => $node->expression(),
            default => null,
        };

        return $operand instanceof Expr\ArrayAccessNode ? $this->values->accessPath($operand, $input) : null;
    }

    /** @return array{string, non-empty-list<int|string>}|null */
    private function keyExistsAccess(Expr\FunctionCallNode $node, HeapFlowState $input): ?array
    {
        $args = $node->arguments();

        if (count($args) !== 2) {
            return null;
        }

        $key = $this->values->key($args[0], $input);
        $name = PhpExpressionTypes::localName($args[1]);

        if ($key === null) {
            return null;
        }

        if ($name !== null) {
            return [$name, [$key]];
        }

        $access = $args[1] instanceof Expr\ArrayAccessNode ? $this->values->accessPath($args[1], $input) : null;

        return $access === null || count($access[1]) >= ArraySnapshot::MAX_DEPTH
            ? null : [$access[0], [...$access[1], $key]];
    }

    /** @param non-empty-list<int|string> $path */
    private static function knownParents(ArraySnapshot $snapshot, array $path): bool
    {
        foreach (array_slice(array: $path, offset: 0, length: -1) as $key) {
            $cell = $snapshot->read($key);

            if ($cell === null || $cell->array === null || !$cell->type->equivalent(AbstractType::of(Kind::Array_))) {
                return false;
            }

            $snapshot = $cell->array;
        }

        return true;
    }

    /** @return array{AbstractType, bool} */
    private static function constraint(Node $node, bool $truth): array
    {
        if ($node instanceof Expr\IssetNode) {
            $type = $truth
                ? AbstractType::of(...array_filter(Kind::cases(), static fn(Kind $kind): bool => $kind !== Kind::Null_))
                : AbstractType::of(Kind::Null_);

            return [$type, !$truth];
        }

        if ($node instanceof Expr\EmptyNode) {
            // Broad scalar/array/object categories can contain either truth value.
            $excluded = $truth ? [Kind::True_] : [Kind::Null_, Kind::False_];
            $type = AbstractType::of(...array_filter(Kind::cases(), static fn(Kind $kind): bool => !in_array(needle: $kind, haystack: $excluded, strict: true)));

            return [$type, $truth];
        }

        return [$truth ? AbstractType::unknown() : AbstractType::bottom(), !$truth];
    }
}
