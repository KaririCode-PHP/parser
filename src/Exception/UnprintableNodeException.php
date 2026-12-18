<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: UnprintableNodeException ──────────────────────────────
// A node the PrettyPrinter cannot print safely (code 9991).
// ─────────────────────────────────────────────────────────────────────

/**
 * The PrettyPrinter was given a node it cannot print as code that parses
 * back to it, such as the ErrorNode of a recovered parse. The caller chose
 * the tree, so only a change of its code fixes it (E-076).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4): a
 * kariricode/contract Configuration failure, code PS_9991
 * (PsCode::UnprintableNode). Its private constructor fixes the code; each
 * named constructor states one rule. It implements ConfigurationException,
 * so a catch of that name takes it with the other failures of the parser's
 * setup.
 *
 * Preconditions: built only by its named constructors; the kind is the
 * name of a NodeKind case, quoted, and typed data.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     (new PrettyPrinter())->print($recoveredTree);   // UnprintableNodeException PS_9991
 *
 * References: ADR-011, ADR-024; KaririCode Specification 4.8.1 §8.4.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class UnprintableNodeException extends ConfigurationBase implements ConfigurationException
{
    /** The NodeKind case of the node, by name. */
    public private(set) string $kind = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: PsCode::UnprintableNode, message: $message);
    }

    public static function ofKind(string $kind): self
    {
        $failure = new self('PrettyPrinter cannot safely print node ' . self::quote($kind));
        $failure->kind = $kind;

        return $failure;
    }
}
