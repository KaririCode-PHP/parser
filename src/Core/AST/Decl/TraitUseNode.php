<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a `use` of traits inside a class, with its
 * adaptations; kind() is NodeKind::TraitUse.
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
 * use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php class Order { use Timestamps, SoftDeletes; }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $use = $class->members()[0];
 * assert($use instanceof TraitUseNode);
 * assert(count($use->traits()) === 2 && $use->adaptations() === []);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class TraitUseNode extends Node
{
    /**
     * @param list<Node> $traits
     * @param list<Node> $adaptations
     */
    public function __construct(
        private readonly array $traits,
        private readonly array $adaptations,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::TraitUse;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return [...$this->traits, ...$this->adaptations];
    }
    /** @return list<Node> */ public function traits(): array
    {
        return $this->traits;
    }
    /** @return list<Node> */ public function adaptations(): array
    {
        return $this->adaptations;
    }
}
