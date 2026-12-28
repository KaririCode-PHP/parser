<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Interpolated String ──────────────────────────────────────────────
//
// Parts alternate between LiteralNode(EncapsedStringPart) — decoded text —
// and embedded expressions. raw() is the source lexeme, used by printers
// for byte-exact round-trips.

/**
 * The syntax-tree node for a double-quoted string, heredoc or backtick
 * literal with embedded expressions, as decoded literal parts and
 * expressions; kind() is NodeKind::Interpolation.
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
 * use KaririCode\Parser\Core\AST\Expr\InterpolatedStringNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\InterpolationKind;
 *
 * $code = '<?php "Hello {$user->name}";';
 * $node = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 *
 * assert($node instanceof InterpolatedStringNode);
 * assert($node->interpolationKind() === InterpolationKind::DoubleQuoted);
 * assert(count($node->parts()) === 2);
 * ```
 *
 * References: ADR-001 (string interpolation). ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class InterpolatedStringNode extends Node
{
    /** @param list<Node> $parts */
    public function __construct(
        private readonly InterpolationKind $interpolationKind,
        private readonly array             $parts,
        private readonly string            $raw,
        private readonly Span              $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Interpolation;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }
    #[\Override]
    public function children(): array
    {
        return $this->parts;
    }
    public function interpolationKind(): InterpolationKind
    {
        return $this->interpolationKind;
    }
    /** @return list<Node> */
    public function parts(): array
    {
        return $this->parts;
    }
    public function raw(): string
    {
        return $this->raw;
    }
}
