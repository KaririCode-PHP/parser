<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Expr;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * String literal: "hello", 'world'
 */
final class String_ extends AbstractNode
{
    public function __construct(
        private readonly string $value,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Expr_String';
    }

    public function children(): array
    {
        return [];
    }

    public function value(): string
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
