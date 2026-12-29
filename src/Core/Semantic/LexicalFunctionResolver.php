<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;

/**
 * Resolves direct function names using a certified source lexical context.
 *
 * Preconditions: indexed declarations are loaded, no runtime replacement.
 * Ambiguous namespace/global fallback is never silently selected.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\UseNode;
 * use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalFunctionResolver;
 * use KaririCode\Parser\Core\Semantic\LexicalNameContext;
 *
 * $source = '<?php use function Billing\total as sum; sum();';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast !== null);
 * [$import, $statement] = $ast->children();
 * assert($import instanceof UseNode);
 * $call = $statement->children()[0];
 * assert($call instanceof FunctionCallNode);
 *
 * $context = (new LexicalNameContext('App'))->withImport($import);
 *
 * assert(LexicalFunctionResolver::resolve($call, $context) === 'billing\total');
 * assert(LexicalFunctionResolver::resolve($call, null) === null);
 * ```
 *
 * References: PHP namespace function resolution.
 *
 * @experimental
 */
final class LexicalFunctionResolver
{
    public static function resolve(FunctionCallNode $call, ?LexicalNameContext $context): ?string
    {
        $qualified = TransitiveFunctionEffects::qualifiedName($call);

        if ($qualified !== null || $context === null) {
            return $qualified;
        }

        $callee = $call->callee();

        if (!$callee instanceof NameNode || $callee->attribute('parenthesized') === true) {
            return null;
        }

        $names = $context->functionCandidates($callee->name());

        return count($names) === 1 ? $names[0] : null;
    }
}
