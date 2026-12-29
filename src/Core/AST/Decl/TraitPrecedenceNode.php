<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a trait conflict rule, `T::method insteadof U;`:
 * the method of one trait wins over the same method of the others; kind()
 * is NodeKind::TraitPrecedence.
 *
 * Preconditions: built by the parser inside a TraitUseNode; the trait and
 * the insteadof list are name nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Decl\TraitPrecedenceNode;
 * use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $code = '<?php class Robot { use Greets, Waves { Greets::greet insteadof Waves; } }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode && $class->members()[0] instanceof TraitUseNode);
 *
 * $rule = $class->members()[0]->adaptations()[0];
 * assert($rule instanceof TraitPrecedenceNode);
 * assert($rule->method() === 'greet' && count($rule->insteadof()) === 1);
 * ```
 *
 * References: php.net, "Traits" (conflict resolution); ADR-012. ARFA 1.3
 * P1: immutable state.
 *
 * @api
 */
final class TraitPrecedenceNode extends Node
{
    /** @param list<Node> $insteadof */
    public function __construct(
        private readonly Node   $trait,
        private readonly string $method,
        private readonly array  $insteadof,
        private readonly Span   $nodeSpan,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::TraitPrecedence;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [$this->trait, ...$this->insteadof];
    }

    public function trait(): Node
    {
        return $this->trait;
    }

    public function method(): string
    {
        return $this->method;
    }

    /** @return list<Node> */
    public function insteadof(): array
    {
        return $this->insteadof;
    }
}
