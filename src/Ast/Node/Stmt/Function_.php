<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Stmt;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * Function declaration: function test() { ... }
 */
final class Function_ extends AbstractNode
{
    public function __construct(
        private readonly string $name,
        private readonly array $parameters,
        private readonly ?string $returnType,
        private readonly array $statements,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Stmt_Function';
    }

    public function children(): array
    {
        return [
            'parameters' => $this->parameters,
            'statements' => $this->statements,
        ];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function returnType(): ?string
    {
        return $this->returnType;
    }

    public function statements(): array
    {
        return $this->statements;
    }

    public function parameterCount(): int
    {
        return count($this->parameters);
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        $data['name'] = $this->name;
        $data['returnType'] = $this->returnType;
        $data['parameterCount'] = $this->parameterCount();

        return $data;
    }
}
