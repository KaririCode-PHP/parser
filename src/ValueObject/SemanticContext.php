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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NameBinder;
 * use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
 * use KaririCode\Parser\Enum\PhpVersion;
 * use KaririCode\Parser\ValueObject\SemanticContext;
 *
 * $ast = (new PhpParser())->parse('<?php echo 1;')->ast;
 * assert($ast !== null);
 * $symbols = (new NameBinder())->bind($ast, new DiagnosticBag());
 * $bag = new DiagnosticBag();
 *
 * $context = new SemanticContext(targetVersion: PhpVersion::Php84);
 * (new PhpTypeChecker())->checkForVersion($ast, $symbols, $bag, $context);
 *
 * assert($context->budget === null && $bag->errors() === []);
 * ```
 *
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
