<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node\Stmt;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Position;

/**
 * Class declaration: class User { ... }
 */
final class Class_ extends AbstractNode
{
    public function __construct(
        private readonly string $name,
        private readonly array $modifiers,
        private readonly ?string $extends,
        private readonly array $implements,
        private readonly array $statements,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Stmt_Class';
    }

    public function children(): array
    {
        return ['statements' => $this->statements];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function modifiers(): array
    {
        return $this->modifiers;
    }

    public function extends(): ?string
    {
        return $this->extends;
    }

    public function implements(): array
    {
        return $this->implements;
    }

    public function statements(): array
    {
        return $this->statements;
    }

    public function isAbstract(): bool
    {
        return in_array('abstract', $this->modifiers, true);
    }

    public function isFinal(): bool
    {
        return in_array('final', $this->modifiers, true);
    }

    public function isReadonly(): bool
    {
        return in_array('readonly', $this->modifiers, true);
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        $data['name'] = $this->name;
        $data['modifiers'] = $this->modifiers;
        $data['extends'] = $this->extends;
        $data['implements'] = $this->implements;

        return $data;
    }
}
