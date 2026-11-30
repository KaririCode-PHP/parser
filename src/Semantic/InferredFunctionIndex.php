<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\FunctionNode;
use KaririCode\Parser\AST\Expr\FunctionCallNode;
use KaririCode\Parser\AST\Expr\NameNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\AST\Stmt\NopNode;

/**
 * Immutable index of inferred summaries for unconditional global functions.
 *
 * Preconditions: supplied declarations are compiler-valid and loaded in the
 * analysed runtime; no replacements or ambient/destructor effects.
 * Thread-safety: immutable.
 * Side effects: none; no reflection, autoload or source execution.
 * Example: resolve an explicitly fully qualified function call.
 * References: PHP function name resolution and procedure summaries.
 */
final readonly class InferredFunctionIndex
{
    private const int MAX_FUNCTIONS = 256;

    /** @param array<string, FunctionEffectSummary|null> $summaries */
    private function __construct(private array $summaries) {}

    public static function fromGlobalBlock(BlockNode $block): ?self
    {
        $summaries = [];

        foreach ($block->statements() as $node) {
            if ($node instanceof NopNode) {
                continue;
            }

            if (!$node instanceof FunctionNode) {
                return null;
            }

            $name = strtolower($node->name());

            if ($name === '' || array_key_exists($name, $summaries) || count($summaries) >= self::MAX_FUNCTIONS) {
                return null;
            }

            $summaries[$name] = AutomaticFunctionEffects::infer($node);
        }

        return new self($summaries);
    }

    public function resolve(FunctionCallNode $call): ?FunctionEffectSummary
    {
        $callee = $call->callee();

        if (!$callee instanceof NameNode || $callee->attribute('parenthesized') === true) {
            return null;
        }

        $name = $callee->name();

        return str_starts_with($name, '\\') ? $this->summaries[strtolower(substr($name, 1))] ?? null : null;
    }
}
