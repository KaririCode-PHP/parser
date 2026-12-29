<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;

/**
 * Retains AST identity alongside a lexical scope.
 *
 * Preconditions: node belongs to the indexed source unit.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalNameContext;
 * use KaririCode\Parser\Core\Semantic\LexicalScope;
 * use KaririCode\Parser\Core\Semantic\LexicalSite;
 *
 * $call = (new PhpParser())->parse('<?php total();')->ast?->children()[0]->children()[0];
 * assert($call !== null);
 *
 * $site = new LexicalSite($call, new LexicalScope(new LexicalNameContext('App\Billing')));
 *
 * assert($site->node === $call);
 * assert($site->scope->names->namespace === 'App\Billing');
 * ```
 *
 * References: identity-based AST annotations.
 *
 * @experimental
 */
final readonly class LexicalSite
{
    public function __construct(public Node $node, public LexicalScope $scope) {}
}
