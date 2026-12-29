<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;

/**
 * Carries one finding of a pass: its code (9500–9999), severity, pass,
 * message and the span of source it is about. An error demoted inside a
 * cascade window (code 9603, Info) keeps the primary error's code in
 * `cascadeOf`.
 *
 * Preconditions: the message states what is wrong; where comes from the
 * span, which formatters and the LSP bridge print.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Enum\PassKind;
 * use KaririCode\Parser\Enum\Severity;
 * use KaririCode\Parser\ValueObject\Diagnostic;
 * use KaririCode\Parser\ValueObject\Position;
 * use KaririCode\Parser\ValueObject\Span;
 *
 * $at = new Position(line: 1, column: 6, offset: 6);
 * $bag = new DiagnosticBag();
 *
 * $bag->add(new Diagnostic(
 *     code: DiagnosticCode::UNEXPECTED_TOKEN,
 *     severity: Severity::Error,
 *     pass: PassKind::Parse,
 *     message: "Unexpected ';'",
 *     span: new Span($at, $at),
 * ));
 *
 * assert($bag->errors()[0]->code === 9601);
 * ```
 *
 * References: SPEC-001 (codes); ADR-007. ARFA 1.3 P5: every finding names
 * its pass.
 *
 * @api
 */
final readonly class Diagnostic
{
    public function __construct(
        public int      $code,
        public Severity $severity,
        public PassKind $pass,
        public string   $message,
        public Span     $span,
        public ?int     $cascadeOf = null,
    ) {}
}
