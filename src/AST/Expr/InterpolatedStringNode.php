<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST\Expr;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\InterpolationKind;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Interpolated String ──────────────────────────────────────────────
//
// Parts alternate between LiteralNode(EncapsedStringPart) — decoded text —
// and embedded expressions. raw() is the source lexeme, used by printers
// for byte-exact round-trips.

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
