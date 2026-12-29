<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a class constant or static property read, or
 * `::class`; kind() is NodeKind::ClassConstAccess.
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
 * use KaririCode\Parser\Core\AST\Expr\ClassConstAccessNode;
 * use KaririCode\Parser\Core\AST\Expr\NameNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php Status::Paid;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ClassConstAccessNode);
 * assert($node->class_() instanceof NameNode && $node->class_()->name() === 'Status');
 * assert($node->member() === 'Paid');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ClassConstAccessNode extends Node
{
    public function __construct(
        private readonly Node   $class_,
        private readonly string $member,
        private readonly Span   $nodeSpan,
        private readonly ?Node  $nameExpression = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ClassConstAccess;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [$this->class_, ...($this->nameExpression !== null ? [$this->nameExpression] : [])];
    }
    public function class_(): Node
    {
        return $this->class_;
    }
    public function member(): string
    {
        return $this->member;
    }

    /** Dynamic member name (`$obj->$name`, `$obj->{expr}`), else null. */
    public function nameExpression(): ?Node
    {
        return $this->nameExpression;
    }
}
