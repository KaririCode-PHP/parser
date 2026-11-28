<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Stmt;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

final class InlineHtmlNode extends Node
{
    public function __construct(
        private readonly string $content,
        private readonly Span   $nodeSpan,
    ) {}

    public function kind(): NodeKind { return NodeKind::InlineHtml; }
    public function span(): Span { return $this->nodeSpan; }
    public function children(): array { return []; }
    public function content(): string { return $this->content; }
}
