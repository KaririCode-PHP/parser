<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

// ── Event Dispatcher Bridge ──────────────────────────────────────────
//
// Duck-typed bridge to kariricode/event-dispatcher. Emits
// pass-completion events for observability (SPEC-003 §P5).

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
