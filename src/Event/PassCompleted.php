<?php

declare(strict_types=1);

namespace KaririCode\Parser\Event;

use KaririCode\Parser\Enum\PassKind;

/**
 * Reports that one pass of a parse finished: which pass, how long it took,
 * and how many diagnostics it reported.
 *
 * Preconditions: `durationMs` >= 0; built by KaririCodeEventDispatcherBridge
 * from a ParseResult or by the host.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $slow = static fn(PassCompleted $event): bool => $event->durationMs > 50.0;
 *
 * References: SPEC-003 §P5; PSR-14, whose listener providers match events
 * by class. ARFA 1.3 P5: observable passes.
 *
 * @api
 */
final readonly class PassCompleted
{
    public function __construct(
        public PassKind $pass,
        public float $durationMs,
        public int $diagnosticCount,
    ) {}
}
