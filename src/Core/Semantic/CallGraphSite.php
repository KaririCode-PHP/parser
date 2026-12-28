<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;

/**
 * One syntactic call site and its exhaustive known target identities.
 *
 * Preconditions: empty targets mean unresolved, not an impossible call.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\CallGraphSite;
 *
 * $call = (new PhpParser())->parse('<?php $gateway->charge();')->ast?->children()[0]->children()[0];
 * assert($call instanceof MethodCallNode);
 *
 * $site = new CallGraphSite($call, ['pixgateway::charge', 'cardgateway::charge']);
 * assert(!$site->isUnresolved() && count($site->targets) === 2);
 * assert((new CallGraphSite($call, []))->isUnresolved());
 * ```
 *
 * References: conservative interprocedural call graphs.
 *
 * @experimental
 */
final readonly class CallGraphSite
{
    /** @param list<string> $targets */
    public function __construct(
        public Node $node,
        public array $targets,
    ) {}

    public function isUnresolved(): bool
    {
        return $this->targets === [];
    }
}
