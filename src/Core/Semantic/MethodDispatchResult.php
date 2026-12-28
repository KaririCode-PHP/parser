<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Exhaustive bounded alternatives for one successfully resolved call.
 *
 * Preconditions: every possible receiver is represented; alternatives may
 * select the same implementation with different late-static contexts.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\MethodNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\MethodDispatchResult;
 * use KaririCode\Parser\Core\Semantic\ResolvedMethod;
 *
 * $method = (new PhpParser())->parse('<?php class Base { function total() {} }')
 *     ->ast?->children()[0]->children()[0];
 * assert($method instanceof MethodNode);
 *
 * $result = new MethodDispatchResult([
 *     new ResolvedMethod('base', $method, 'invoice'),
 *     new ResolvedMethod('base', $method, 'receipt'),
 * ]);
 * $unique = $result->uniqueImplementation();
 *
 * assert($unique?->key() === 'base::total');
 * assert($unique->calledClass === null);   // one body, but two possible classes
 * ```
 *
 * References: conservative call graph construction.
 *
 * @experimental
 */
final readonly class MethodDispatchResult
{
    /** @param non-empty-list<ResolvedMethod> $targets */
    public function __construct(public array $targets) {}

    public function uniqueImplementation(): ?ResolvedMethod
    {
        $first = $this->targets[0];
        $calledClass = $first->calledClass;

        foreach ($this->targets as $target) {
            if ($target->key() !== $first->key()) {
                return null;
            }

            if ($target->calledClass !== $calledClass) {
                $calledClass = null;
            }
        }

        return new ResolvedMethod(owner: $first->owner, declaration: $first->declaration, calledClass: $calledClass);
    }
}
