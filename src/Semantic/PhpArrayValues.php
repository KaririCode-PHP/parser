<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Restricted AST evaluation of flat arrays and exact offset operations.
 *
 * Preconditions: no reference cells, nested arrays, implicit callbacks or
 * hidden writes. Unsupported keys and values are rejected, never executed.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: new PhpArrayValues().
 * References: PHP array key normalization and copy-on-write semantics.
 */
final readonly class PhpArrayValues
{
    public function __construct(private PhpExpressionTypes $expressions = new PhpExpressionTypes()) {}

    public function literal(Expr\ArrayLiteralNode $node, HeapFlowState $input): ?ArraySnapshot
    {
        $snapshot = ArraySnapshot::empty();
        $explicit = false;

        foreach ($node->items() as $index => $item) {
            if ($item === null || $item->isUnpack()) {
                return null;
            }

            $key = $this->literalKey(item: $item, index: $index, explicit: $explicit);
            $value = $this->cell($item->value(), $input);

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

    public function cell(Node $node, HeapFlowState $input): ?HeapCell
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            $type = $input->types->typeOf($name);
            $points = $input->points->pointsTo($name);

            return $type->contains(Kind::Array_) || $points->isUnknown ? null : new HeapCell($type, $points);
        }

        if (!$node instanceof Expr\LiteralNode) {
            return null;
        }

        $type = $this->expressions->evaluate($node, $input->types);

        return $type->isUnknown() ? null : new HeapCell($type, PointsToSet::nonHeap());
    }

    public function key(?Node $node): int|string|null
    {
        if (!$node instanceof Expr\LiteralNode) {
            return null;
        }

        $value = $node->value();

        if ($node->literalKind() === TokenKind::LiteralInteger && preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $value) === 1) {
            return (int) $value;
        }

        if ($node->literalKind() === TokenKind::LiteralString && preg_match("/\A'[a-zA-Z0-9_:-]*'\z/", $value) === 1) {
            return substr(string: $value, offset: 1, length: -1);
        }

        return null;
    }

    private function literalKey(Expr\ArrayItemNode $item, int $index, bool $explicit): int|string|null
    {
        $key = $item->key();

        return $key === null ? ($explicit ? null : $index) : $this->key($key);
    }
}
