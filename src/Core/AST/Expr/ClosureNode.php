<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a closure, with its `use` variables; kind() is
 * NodeKind::Closure.
 *
 * Preconditions: built by the parser from a span of source; its children
 * are nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\ClosureNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php function (int $cents) use (&$sum): void { $sum += $cents; };';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ClosureNode);
 * assert(count($node->params()) === 1 && count($node->uses()) === 1);
 * assert($node->body() !== null);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ClosureNode extends Node
{
    /**
     * @param list<ParamNode> $params
     * @param list<Node> $uses
     */
    public function __construct(
        private readonly bool  $isStatic,
        private readonly bool  $returnsRef,
        private readonly array $params,
        private readonly array $uses,
        private readonly ?Node $returnType,
        private readonly ?Node $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Closure;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->syntaxAttributeGroups(), ...$this->params, ...$this->uses, ...($this->returnType !== null ? [$this->returnType] : []), ...($this->body !== null ? [$this->body] : [])];
    }
    public function isStatic(): bool
    {
        return $this->isStatic;
    }
    public function returnsRef(): bool
    {
        return $this->returnsRef;
    }
    /** @return list<ParamNode> */ public function params(): array
    {
        return $this->params;
    }
    /** @return list<Node> */ public function uses(): array
    {
        return $this->uses;
    }
    public function returnType(): ?Node
    {
        return $this->returnType;
    }
    public function body(): ?Node
    {
        return $this->body;
    }
}
