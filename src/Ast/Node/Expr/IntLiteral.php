<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Expr;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * Integer literal: 42, 0x2A, 0b101010
 */
final class IntLiteral extends AbstractNode
{
    public function __construct(
        private readonly int $value,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_IntLiteral';
    }

    public function children(): array
    {
        return [];
    }

    public function value(): int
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
