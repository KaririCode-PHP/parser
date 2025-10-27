<?php

declare(strict_types=1);

namespace KaririCode\Parser\Ast\Node;

use KaririCode\Parser\Ast\AbstractNode;
use KaririCode\Parser\Contract\Node;
use KaririCode\Parser\Contract\Position;

/**
 * Root AST node representing a complete PHP program.
 */
final class Program extends AbstractNode
{
    /**
     * @param array<Node> $statements
     */
    public function __construct(
        private readonly array $statements,
        Position $position,
        array $attributes = [],
    ) {
        parent::__construct($position, $attributes);
    }

    public function getType(): string
    {
        return 'Program';
    }

    public function children(): array
    {
        return ['statements' => $this->statements];
    }

    /**
     * @return array<Node>
     */
    public function statements(): array
    {
        return $this->statements;
    }

    public function isEmpty(): bool
    {
        return empty($this->statements);
    }

    public function statementCount(): int
    {
        return count($this->statements);
    }

    public function toArray(): array
    {
        $data = parent::toArray();
        $data['statementCount'] = $this->statementCount();

        return $data;
    }
}
