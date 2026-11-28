<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Expr\VariableNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// One item of `static $a = 1, $b;` — mirrors the grammar's static_var.

final class StaticVariableNode extends Node
{
    public function __construct(
        private readonly VariableNode $variable,
        private readonly ?Node        $default,
        private readonly Span         $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::StaticVariable;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->variable, ...($this->default !== null ? [$this->default] : [])];
    }
    public function variable(): VariableNode
    {
        return $this->variable;
    }
    public function default_(): ?Node
    {
        return $this->default;
    }
}
