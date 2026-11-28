<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Operator Associativity ───────────────────────────────────────────
//
// ADR-001 §3.2. Encodes the three associativity modes used by the
// Pratt TDOP expression engine.

enum OperatorAssociativity
{
    case Left;
    case Right;
    case None;
}
