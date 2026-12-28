<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Stmt;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for `__halt_compiler();`, which ends what Zend
 * compiles: remaining() is the source after its `;` or `?>`, data rather
 * than code, as nikic/php-parser's HaltCompiler holds it; kind() is
 * NodeKind::HaltCompiler.
 *
 * Preconditions: built by the parser from a span of source that covers
 * the statement, not the data.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\HaltCompilerNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php echo 1; __halt_compiler();raw data';
 * $node = (new PhpParser())->parse($code)->ast?->children()[1];
 *
 * assert($node instanceof HaltCompilerNode);
 * assert($node->remaining() === 'raw data');
 * ```
 *
 * References: ADR-001. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class HaltCompilerNode extends Node
{
    public function __construct(
        private readonly string $remaining,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::HaltCompiler;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [];
    }

    /** The bytes after the statement, as they are in the source. */
    public function remaining(): string
    {
        return $this->remaining;
    }
}
