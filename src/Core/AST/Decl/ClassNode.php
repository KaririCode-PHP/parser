<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a class declaration: modifiers, parent,
 * interfaces and members; also anonymous classes; kind() is
 * NodeKind::Class_.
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
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Expr\NameNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php final class Order extends Model implements Countable {}';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($class instanceof ClassNode);
 * assert($class->name() === 'Order' && $class->isFinal());
 * assert($class->extends_() instanceof NameNode && $class->extends_()->name() === 'Model');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ClassNode extends Node
{
    /**
     * @param list<Node>               $implements
     * @param list<Node>               $members
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly string  $name,
        private readonly bool    $isAbstract,
        private readonly bool    $isFinal,
        private readonly bool    $isReadonly,
        private readonly ?Node   $extends,
        private readonly array   $implements,
        private readonly array   $members,
        private readonly array   $attributeGroups,
        private readonly Span    $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Class_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [
            ...$this->attributeGroups,
            ...($this->extends !== null ? [$this->extends] : []),
            ...$this->implements,
            ...$this->members,
        ];
    }

    public function name(): string
    {
        return $this->name;
    }
    public function isAnonymous(): bool
    {
        return $this->name === '';
    }
    public function isAbstract(): bool
    {
        return $this->isAbstract;
    }
    public function isFinal(): bool
    {
        return $this->isFinal;
    }
    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }
    public function extends_(): ?Node
    {
        return $this->extends;
    }
    /** @return list<Node> */
    public function implements_(): array
    {
        return $this->implements;
    }
    /** @return list<Node> */
    public function members(): array
    {
        return $this->members;
    }
    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
}
