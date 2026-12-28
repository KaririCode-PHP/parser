<?php

declare(strict_types=1);

namespace KaririCode\Parser\Integration;

use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Event\PassCompleted;
use KaririCode\Parser\ValueObject\ParseResult;

/**
 * Reports completed passes as PassCompleted events to a dispatcher the
 * host passes, an object with dispatch() (a PSR-14 dispatcher, say):
 * emitResult() sends one event per pass a ParseResult timed.
 *
 * Preconditions: the dispatcher, if any, accepts any event object.
 *
 * Thread-safety: stateless apart from the dispatcher it holds.
 *
 * Side effects: dispatch() on the host's dispatcher.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\PassKind;
 * use KaririCode\Parser\Event\PassCompleted;
 * use KaririCode\Parser\Integration\KaririCodeEventDispatcherBridge;
 *
 * $dispatcher = new class {
 *     public array $passes = [];
 *
 *     public function dispatch(PassCompleted $event): void
 *     {
 *         $this->passes[] = $event->pass;
 *     }
 * };
 *
 * $result = (new PhpParser())->parse('<?php echo 1;');
 * (new KaririCodeEventDispatcherBridge($dispatcher))->emitResult($result);
 *
 * assert(in_array(PassKind::Parse, $dispatcher->passes, true));
 * ```
 *
 * References: SPEC-003 §P5; PSR-14. ARFA 1.3 P5: observable passes.
 *
 * @api
 */
final class KaririCodeEventDispatcherBridge
{
    public function __construct(
        private readonly ?object $dispatcher = null,
    ) {}

    /** One event per pass the result timed, in the order of PassKind, with that pass's diagnostics. */
    public function emitResult(ParseResult $result): void
    {
        foreach (PassKind::cases() as $pass) {
            if (isset($result->passTimings[$pass->name])) {
                $this->emitPassCompleted(
                    pass: $pass,
                    durationMs: $result->passTimings[$pass->name],
                    diagnosticCount: \count($result->diagnostics->forPass($pass)),
                );
            }
        }
    }

    public function emitPassCompleted(PassKind $pass, float $durationMs, int $diagnosticCount): void
    {
        if ($this->dispatcher !== null && method_exists($this->dispatcher, 'dispatch')) {
            $this->dispatcher->dispatch(new PassCompleted(pass: $pass, durationMs: $durationMs, diagnosticCount: $diagnosticCount));
        }
    }
}
