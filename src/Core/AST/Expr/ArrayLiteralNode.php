<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// A null item marks a skipped position in destructuring: `[, $b] = $a`.

/**
 * The syntax-tree node for an array literal, short or `array()`; also a
 * destructuring target; kind() is NodeKind::ArrayLiteral.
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
 * use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php ["id" => 7, "tags" => []];';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof ArrayLiteralNode);
 * assert(count($node->items()) === 2 && !$node->isLongSyntax());
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class ArrayLiteralNode extends Node
{
    /** @param list<ArrayItemNode|null> $items */
    public function __construct(
        private readonly array $items,
        private readonly Span  $nodeSpan,
        private readonly bool  $longSyntax = false,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArrayLiteral;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return array_values(array_filter($this->items, static fn(?ArrayItemNode $i): bool => $i !== null));
    }
    /** @return list<ArrayItemNode|null> */
    public function items(): array
    {
        return $this->items;
    }
    public function isLongSyntax(): bool
    {
        return $this->longSyntax;
    }
}
