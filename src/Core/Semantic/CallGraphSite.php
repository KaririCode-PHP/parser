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
 * Example: a virtual call with two possible method implementations.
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
