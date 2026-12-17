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
 * Example: two subclasses dispatch to a shared parent implementation.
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
