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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 *
 * $source = '<?php namespace App { class Cart { function add() { log(); } } }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $class = $ast->children()[0]->children()[0];
 * $call = $class->children()[0]->children()[0]->children()[0]->children()[0];
 *
 * $scope = LexicalContextIndex::fromBlock($ast)?->scopeOf($call);
 *
 * assert($scope?->class === 'app\cart' && $scope->callable === 'app\cart::add');
 * ```
 *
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
