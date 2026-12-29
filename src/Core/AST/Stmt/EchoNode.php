<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for an `echo` statement or `<?=` tag; kind() is
 * NodeKind::Echo_.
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
 * use KaririCode\Parser\Core\AST\Stmt\EchoNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php echo $title, PHP_EOL;';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0];
 *
 * assert($node instanceof EchoNode);
 * assert(count($node->expressions()) === 2);
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class EchoNode extends Node
{
    /** @param list<Node> $expressions */
    public function __construct(
        private readonly array $expressions,
        private readonly Span  $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Echo_;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->expressions;
    }
    /** @return list<Node> */
    public function expressions(): array
    {
        return $this->expressions;
    }
}
