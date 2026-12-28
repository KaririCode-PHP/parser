<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

/**
 * The syntax-tree node for a trait alias rule, `[T::]method as [modifier]
 * [alias];`: a method of a used trait under another name, another
 * visibility, or final; kind() is NodeKind::TraitAlias. modifier() keeps
 * any other modifier Zend's grammar reads there (`static`, `abstract`,
 * `readonly`, a set visibility), which no alias takes: Zend refuses it
 * as it parses or compiles the rule.
 *
 * Preconditions: built by the parser inside a TraitUseNode; at most one of
 * visibility, final and modifier is set, and an alias or one of them is
 * present.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Decl\TraitAliasNode;
 * use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\Visibility;
 *
 * $code = '<?php class Robot { use Waves { Waves::greet as protected wave; } }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode && $class->members()[0] instanceof TraitUseNode);
 *
 * $rule = $class->members()[0]->adaptations()[0];
 * assert($rule instanceof TraitAliasNode && $rule->method() === 'greet');
 * assert($rule->alias() === 'wave' && $rule->visibility() === Visibility::Protected);
 * ```
 *
 * References: php.net, "Traits" (changing method visibility); RFC "Allow
 * final modifier on method from trait" (PHP 8.3); ADR-012. ARFA 1.3 P1:
 * immutable state.
 *
 * @api
 */
final class TraitAliasNode extends Node
{
    public function __construct(
        private readonly ?Node       $trait,
        private readonly string      $method,
        private readonly ?Visibility $visibility,
        private readonly bool        $isFinal,
        private readonly ?string     $alias,
        private readonly Span        $nodeSpan,
        private readonly ?string     $modifier = null,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::TraitAlias;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return $this->trait === null ? [] : [$this->trait];
    }

    public function trait(): ?Node
    {
        return $this->trait;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function visibility(): ?Visibility
    {
        return $this->visibility;
    }

    public function isFinal(): bool
    {
        return $this->isFinal;
    }

    public function alias(): ?string
    {
        return $this->alias;
    }

    /** The modifier other than a visibility or final, in lower case (`static`, `abstract`, `readonly`, `public(set)`…), or null. */
    public function modifier(): ?string
    {
        return $this->modifier;
    }
}
