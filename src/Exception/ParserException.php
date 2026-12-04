<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Exception\ErrorCode;

// ── Exception: ParserException ───────────────────────────────────────
// Marker of every exception the package throws.
// ─────────────────────────────────────────────────────────────────────

/**
 * The marker every exception of kariricode/parser implements, so one
 * `catch` covers the package, as the class of the same name did in 4.1.0.
 * Syntax and semantic errors are diagnostics, never exceptions (ADR-002):
 * exceptions report a parser that is set up wrongly.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $result = (new PhpParser())->parse($source);
 *     } catch (ParserException $e) {
 *         $logger->error($e->getMessage(), ['code' => $e->errorCode->value]);
 *     }
 *
 * References: ADR-002, ADR-011; Spec V4.3.3 §8.4. ARFA 1.3 P5: one catch
 * point, coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
interface ParserException extends ExceptionInterface
{
    /** The PsCode case of the failure; `getCode()` is its integer. */
    public ErrorCode $errorCode { get; }
}
