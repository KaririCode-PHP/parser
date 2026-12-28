<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Semantic\SymbolTable;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Optional semantic capability for target-language-specific checks.
 *
 * Preconditions: symbols and budget belong to the same parse.
 * Thread-safety: follows the parent contract.
 * Side effects: adds diagnostics and may abort on a resource limit.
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
 * $code = '<?php class Order { public private(set) static int $count = 0; }';
 * $ast = (new PhpParser())->parse($code)->ast;
 * assert($ast !== null);
 * $checker = new PhpTypeChecker();
 * $bag = new DiagnosticBag();
 * $symbols = (new NameBinder())->bind($ast, $bag);
 *
 * $checker->checkForVersion($ast, $symbols, $bag, new SemanticContext(PhpVersion::Php84));
 * assert($bag->errorCount() > 0);
 * ```
 *
 * References: SPEC-003; ARFA 1.3 P4.
 *
 * @api
 */
interface VersionAwareTypeChecker extends BudgetAwareTypeChecker
{
    public function checkForVersion(Node $ast, SymbolTable $symbols, DiagnosticBag $bag, SemanticContext $context): void;
}
