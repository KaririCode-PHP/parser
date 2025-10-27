<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Expr;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * Float literal: 3.14, 1.5e10
 */
final class FloatLiteral extends AbstractNode
{
    public function __construct(
        private readonly float $value,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_FloatLiteral';
    }

    public function children(): array
    {
        return [];
    }

    public function value(): float
    {
        return $this->value;
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        $data['value'] = $this->value;

        return $data;
    }
}
