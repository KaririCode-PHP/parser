<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;

/**
 * Indexed declaration and its lexical class context.
 *
 * Preconditions: canonical function or method identity.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: a method declared on a final class.
 * References: PHP lexical and nominal name resolution.
 *
 * @experimental
 */
final readonly class CallGraphCallable
{
    public function __construct(
        public string $key,
        public FunctionNode|MethodNode $node,
        public MethodDispatchContext $context = new MethodDispatchContext(),
        public ?LexicalNameContext $lexical = null,
    ) {}
}
