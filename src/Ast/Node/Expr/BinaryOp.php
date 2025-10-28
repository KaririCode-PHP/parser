<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Expr;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Node;
use KaririCode\Parser\Contract\Position;

/**
 * Binary operation: $a + $b, $x == $y, etc.
 */
final class BinaryOp extends AbstractNode
{
    public function __construct(
        private readonly Node $left,
        private readonly string $operator,
        private readonly Node $right,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_BinaryOp';
    }

    public function children(): array
    {
        return [
            'left' => $this->left,
            'right' => $this->right,
        ];
    }

    public function left(): Node
    {
        return $this->left;
    }

    public function operator(): string
    {
        return $this->operator;
    }

    public function right(): Node
    {
        return $this->right;
    }

    public function isArithmetic(): bool
    {
        return in_array($this->operator, ['+', '-', '*', '/', '%', '**'], true);
    }

    public function isComparison(): bool
    {
        return in_array($this->operator, ['==', '===', '!=', '!==', '<', '>', '<=', '>=', '<=>'], true);
    }

    public function isLogical(): bool
    {
        return in_array($this->operator, ['&&', '||', 'and', 'or', 'xor'], true);
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        $data['operator'] = $this->operator;

        return $data;
    }
}
