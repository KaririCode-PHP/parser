<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Restricted AST evaluation of bounded arrays and exact offset operations.
 *
 * Preconditions: no nested reference cells, implicit callbacks or
 * hidden writes. Unsupported keys and values are rejected, never executed.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\PhpArrayValues;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $literal = (new PhpParser())->parse("<?php ['qty' => 2, 'sku' => 'A-1'];")
 *     ->ast?->children()[0]->children()[0];
 * assert($literal instanceof ArrayLiteralNode);
 *
 * $snapshot = (new PhpArrayValues())->literal($literal, HeapFlowState::empty());
 * $cells = $snapshot?->orderedCells();
 *
 * assert($cells !== null && array_keys($cells) === ['qty', 'sku']);
 * assert($cells['qty']->type->equivalent(AbstractType::of(AbstractTypeKind::Integer)));
 * ```
 *
 * References: PHP array key normalization and copy-on-write semantics.
 *
 * @experimental
 */
final readonly class PhpArrayValues
{
    public function __construct(private PhpExpressionTypes $expressions = new PhpExpressionTypes()) {}

    public function literal(Expr\ArrayLiteralNode $node, HeapFlowState $input, int $depth = 1): ?ArraySnapshot
    {
        if ($depth > ArraySnapshot::MAX_DEPTH) {
            return null;
        }

        $snapshot = ArraySnapshot::empty();
        $explicit = false;

        foreach ($node->items() as $index => $item) {
            if ($item === null || $item->isUnpack()) {
                return null;
            }

            $key = $this->literalKey(item: $item, index: $index, explicit: $explicit, input: $input);
            $value = $this->cell(node: $item->value(), input: $input, depth: $depth + 1);

            if ($key === null || $value === null) {
                return null;
            }

            $explicit = $explicit || $item->key() !== null;
            $snapshot = $snapshot->write($key, $value);

            if ($snapshot === null) {
                return null;
            }
        }

        return $snapshot;
    }

    public function cell(Node $node, HeapFlowState $input, int $depth = 1): ?HeapCell
    {
        if ($node instanceof Expr\ArrayLiteralNode) {
            $array = $this->literal(node: $node, input: $input, depth: $depth);

            return $array === null ? null : HeapCell::forArray($array);
        }

        if ($node instanceof Expr\ArrayAccessNode) {
            $cell = $this->readAccess($node, $input);

            return $cell === null || ($cell->type->contains(Kind::Array_) && $cell->array === null) ? null : $cell;
        }

        $name = PhpExpressionTypes::localName($node);

        return $name !== null ? $this->localCell($name, $input) : $this->literalCell($node, $input);
    }

    private function localCell(string $name, HeapFlowState $input): ?HeapCell
    {
        $type = $input->types->typeOf($name);
        $points = $input->points->pointsTo($name);

        if ($type->equivalent(AbstractType::of(Kind::Array_))) {
            $array = $input->arrays->valueOf($name);

            return $array === null || $array->hasReferences() ? null : HeapCell::forArray($array);
        }

        return $type->contains(Kind::Array_) || $points->isUnknown ? null : new HeapCell($type, $points);
    }

    private function literalCell(Node $node, HeapFlowState $input): ?HeapCell
    {
        if (!$node instanceof Expr\LiteralNode) {
            return null;
        }

        $type = $this->expressions->evaluate($node, $input->types);

        return $type->isUnknown() ? null : new HeapCell($type, PointsToSet::nonHeap());
    }

    /** @return array{string, non-empty-list<int|string>}|null */
    public function accessPath(Expr\ArrayAccessNode $node, ?HeapFlowState $input = null): ?array
    {
        $key = $this->key($node->index(), $input);

        if ($key === null) {
            return null;
        }

        $path = [$key];
        $current = $node->array();

        while ($current instanceof Expr\ArrayAccessNode) {
            $key = $this->key($current->index(), $input);

            if ($key === null || count($path) >= ArraySnapshot::MAX_DEPTH) {
                return null;
            }

            $path[] = $key;
            $current = $current->array();
        }

        $path = array_reverse($path);

        $name = PhpExpressionTypes::localName($current);

        return $name === null ? null : [$name, $path];
    }

    private function readAccess(Expr\ArrayAccessNode $node, HeapFlowState $input): ?HeapCell
    {
        $access = $this->accessPath($node, $input);

        if ($access === null) {
            $finite = $this->finiteAccess($node, $input);

            if ($finite === null) {
                return null;
            }

            $snapshot = $input->arrays->valueOf($finite[0]);

            return $snapshot === null || $snapshot->hasReferences() ? null : $snapshot->readCandidates($finite[1]);
        }

        $snapshot = $input->arrays->valueOf($access[0]);
        if ($snapshot === null) {
            return null;
        }

        $cell = $snapshot->readPath($access[1]);

        return $cell !== null && $cell->type->contains(Kind::Array_) && $snapshot->hasReferences() ? null : $cell;
    }

    public function key(?Node $node, ?HeapFlowState $input = null): int|string|null
    {
        if ($input !== null && $node !== null) {
            $name = PhpExpressionTypes::localName($node);

            if ($name !== null) {
                $keys = $input->types->keyCandidates($name);

                return $keys !== null && count($keys) === 1 ? $keys[0] : null;
            }
        }

        return $node instanceof Expr\LiteralNode ? self::literalOffset($node) : null;
    }

    private static function literalOffset(Expr\LiteralNode $node): int|string|null
    {
        $value = $node->value();

        if ($node->literalKind() === TokenKind::LiteralInteger && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $value) === 1) {
            return (int) $value;
        }

        if ($node->literalKind() === TokenKind::LiteralString && preg_match("/\A'[a-zA-Z0-9_:-]*'\z/", $value) === 1) {
            return array_key_first([substr(string: $value, offset: 1, length: -1) => true]);
        }

        return null;
    }

    /** @return non-empty-list<int|string>|null */
    public function keys(Node $node, HeapFlowState $input): ?array
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            return $input->types->keyCandidates($name);
        }

        $key = $this->key($node);

        return $key === null ? null : [$key];
    }

    /** @return array{string, non-empty-list<int|string>}|null */
    public function finiteAccess(Expr\ArrayAccessNode $node, HeapFlowState $input): ?array
    {
        $name = PhpExpressionTypes::localName($node->array());
        $index = $node->index();
        $keys = $index === null ? null : $this->keys($index, $input);

        return $name === null || $keys === null ? null : [$name, $keys];
    }

    /** @return array{string, non-empty-list<int|string>|null}|null */
    public function referenceArraySource(Node $node, HeapFlowState $input): ?array
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name !== null && ($input->arrays->valueOf($name)?->hasReferences() ?? false)) {
            return [$name, null];
        }

        if (!$node instanceof Expr\ArrayAccessNode) {
            return null;
        }

        $access = $this->accessPath($node, $input);

        if ($access === null) {
            return null;
        }

        $snapshot = $input->arrays->valueOf($access[0]);

        return $snapshot !== null && $snapshot->hasReferences() && $snapshot->readPath($access[1])?->array !== null
            ? $access : null;
    }

    public function literalKey(Expr\ArrayItemNode $item, int $index, bool $explicit, ?HeapFlowState $input = null): int|string|null
    {
        $key = $item->key();

        if ($key === null) {
            return $explicit ? null : $index;
        }

        return $this->key($key, $input);
    }
}
