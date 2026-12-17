<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Per-parse semantic configuration.
 *
 * Preconditions: the budget belongs to the current parse.
 * Thread-safety: immutable references; the budget tracks this parse only.
 * Side effects: none on construction.
 * Example: new SemanticContext(targetVersion: PhpVersion::Php84).
 * References: SPEC-003; ARFA 1.3.
 *
 * @api
 */
final readonly class SemanticContext
{
    public function __construct(
        public PhpVersion $targetVersion = PhpVersion::Php86,
        public ?ResourceBudget $budget = null,
    ) {}
}
