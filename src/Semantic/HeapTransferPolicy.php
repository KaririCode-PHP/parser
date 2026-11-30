<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Expr\NewNode;
use KaririCode\Parser\AST\Expr\PropertyAccessNode;

/**
 * Explicit external proof obligations for restricted heap transfers.
 *
 * Preconditions: allocation proof certifies an exact runtime class, a fresh
 * object, no hidden writes, destructor/callback effects or external exposure.
 * Property proof certifies a canonical declaring class, accessible ordinary
 * property storage, no hooks, coercion, reference cells or hidden effects.
 * Proofs must be deterministic and stable under loss of precision.
 * Thread-safety: depends on supplied callbacks.
 * Side effects: callbacks only; no autoload or source execution here.
 * Example: new HeapTransferPolicy() denies every allocation and field write.
 * References: conservative effect summaries and strong-update preconditions.
 */
final readonly class HeapTransferPolicy
{
    /**
     * @param (\Closure(NewNode): ?string)|null $allocationProof
     * @param (\Closure(PropertyAccessNode, AbstractType, AbstractType): ?string)|null $propertyProof
     */
    public function __construct(
        private ?\Closure $allocationProof = null,
        private ?\Closure $propertyProof = null,
    ) {}

    public function allocationClass(NewNode $node): ?string
    {
        $proof = $this->allocationProof;

        return $proof === null ? null : $proof($node);
    }

    public function propertyOwner(PropertyAccessNode $node, AbstractType $receiver, AbstractType $value): ?string
    {
        $proof = $this->propertyProof;

        return $proof === null ? null : $proof(...[$node, $receiver, $value]);
    }
}
