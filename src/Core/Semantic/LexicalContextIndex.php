<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;

/**
 * Immutable lexical annotations and unconditional named declarations.
 *
 * Preconditions: caller supplies a compiler-valid parsed source unit.
 * Thread-safety: immutable.
 * Side effects: none; no source execution.
 * Example: obtain the scope of an expression from the original AST.
 * References: lexical binding and declaration indexing.
 *
 * @experimental
 */
final readonly class LexicalContextIndex
{
    /**
     * @param array<int, LexicalSite> $sites
     * @param array<string, CallGraphCallable> $callables
     * @param array<string, NominalDeclaration> $nominals
     */
    public function __construct(
        private array $sites,
        public array $callables,
        public array $nominals,
    ) {}

    public static function fromBlock(BlockNode $block): ?self
    {
        return (new LexicalContextBuilder())->build($block);
    }

    public function scopeOf(Node $node): ?LexicalScope
    {
        $site = $this->sites[spl_object_id($node)] ?? null;

        return $site !== null && $site->node === $node ? $site->scope : null;
    }
}
