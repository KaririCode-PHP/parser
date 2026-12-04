<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// ── Operator Associativity ───────────────────────────────────────────
//
// ADR-001 §3.2. Encodes the three associativity modes used by the
// Pratt TDOP expression engine.

/**
 * How the Pratt engine groups chained operators of equal binding power: left, right, or not at all, where chaining is an error (PS_9622).
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     BindingPower::associativity(TokenKind::Equal) === OperatorAssociativity::None
 *
 * References: ADR-001 §3.2. ARFA 1.3 E-003: a pure enum.
 *
 * @api
 */
enum OperatorAssociativity
{
    case Left;
    case Right;
    case None;
}
