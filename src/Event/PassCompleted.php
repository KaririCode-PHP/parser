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
 * ```php
 * use KaririCode\Parser\Enum\PassKind;
 * use KaririCode\Parser\Event\PassCompleted;
 *
 * $slow = static fn (PassCompleted $event): bool => $event->durationMs > 50.0;
 * $event = new PassCompleted(PassKind::Parse, durationMs: 72.5, diagnosticCount: 0);
 *
 * assert($slow($event));
 * assert($event->pass === PassKind::Parse);
 * ```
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
