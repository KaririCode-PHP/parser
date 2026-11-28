<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

/**
 * Reports each completed pass — its name, duration and diagnostic count —
 * to a dispatcher the host passes, an object with dispatch().
 *
 * Preconditions: the dispatcher, if any, accepts any event object.
 *
 * Thread-safety: stateless apart from the dispatcher it holds.
 *
 * Side effects: dispatch() on the host's dispatcher.
 *
 * Example:
 *
 *     (new KaririCodeEventDispatcherBridge($dispatcher))->emitPassCompleted('Parse', 1.8, 0);
 *
 * References: SPEC-003 §P5. ARFA 1.3 P5: observable passes.
 */
final class KaririCodeEventDispatcherBridge
{
    /** @var object|null duck-typed dispatcher */
    private ?object $dispatcher;

    public function __construct(?object $dispatcher = null)
    {
        $this->dispatcher = $dispatcher;
    }

    public function emitPassCompleted(string $passName, float $durationMs, int $diagnosticCount): void
    {
        if ($this->dispatcher !== null && method_exists($this->dispatcher, 'dispatch')) {
            $this->dispatcher->dispatch(new class ($passName, $durationMs, $diagnosticCount) {
                public function __construct(
                    public readonly string $pass,
                    public readonly float  $durationMs,
                    public readonly int    $diagnosticCount,
                ) {}
            });
        }
    }
}
