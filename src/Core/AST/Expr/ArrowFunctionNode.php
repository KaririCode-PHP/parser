<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an arrow function; kind() is
 * NodeKind::ArrowFunction.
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
 * use KaririCode\Parser\Core\AST\Expr\ArrowFunctionNode;
 * use KaririCode\Parser\Core\AST\Expr\BinaryNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php fn(int $cents): int => $cents * $factor;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ArrowFunctionNode);
 * assert(count($node->params()) === 1 && !$node->isStatic());
 * assert($node->body() instanceof BinaryNode);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ArrowFunctionNode extends Node
{
    /** @param list<ParamNode> $params */
    public function __construct(
        private readonly bool  $isStatic,
        private readonly bool  $returnsRef,
        private readonly array $params,
        private readonly ?Node $returnType,
        private readonly Node  $body,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrowFunction;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->syntaxAttributeGroups(), ...$this->params, ...($this->returnType !== null ? [$this->returnType] : []), $this->body];
    }
    public function isStatic(): bool
    {
        return $this->isStatic;
    }
    public function returnsRef(): bool
    {
        return $this->returnsRef;
    }
    /** @return list<\KaririCode\Parser\Core\AST\Decl\ParamNode> */
    public function params(): array
    {
        return $this->params;
    }
    public function returnType(): ?Node
    {
        return $this->returnType;
    }
    public function body(): Node
    {
        return $this->body;
    }
}
