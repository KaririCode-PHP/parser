<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class LabelNode extends Node
{
    public function __construct(
        private readonly string $name,
        private readonly Span   $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::Label_; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return []; }
    public function name(): string { return $this->name; }
}
