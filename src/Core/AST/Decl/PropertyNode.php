<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Decl;

use KaririCode\Parser\Core\AST\Expr\PropertyAccessNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Enum\PropertyHookKind;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\ValueObject\Span;

// ── Property Node — ADR-003 ──────────────────────────────────────────
//
// PHP 8.4 property hooks + asymmetric visibility. $hooks is empty (not
// null) for traditional properties; $name is stored without the "$".
//
// Virtual vs backed is DERIVED from the hooks, never mutated in place
// (ARFA 1.3 P1). Per the property-hooks RFC a hooked property is backed
// when a hook reads/writes `$this->name`, or when it declares a
// short-form `set => expr;` (sugar for assigning the backing store).
// Ref: wiki.php.net/rfc/property-hooks §Virtual properties

/**
 * The syntax-tree node for a property: visibility, asymmetric write
 * visibility, type, default and hooks; virtual or backed is derived from
 * the hooks; kind() is NodeKind::Property. name() leaves out the `$`, unlike
 * VariableNode::name().
 *
 * Preconditions: built by the parser from a span of source; its children
 * are nodes of the same tree.
 *
 * Thread-safety: immutable; withAttribute() returns an annotated copy.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\AST\Decl\PropertyNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\Visibility;
 *
 * $code = '<?php class Order { public private(set) int $total = 0; }';
 * $class = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $property = $class->members()[0];
 * assert($property instanceof PropertyNode && $property->name() === 'total');
 * assert($property->writeVisibility() === Visibility::Private);
 * ```
 *
 * References: ADR-003, SPEC-002. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
final class PropertyNode extends Node
{
    /**
     * @param list<PropertyHookNode>   $hooks
     * @param list<AttributeGroupNode> $attributeGroups
     */
    public function __construct(
        private readonly Visibility  $visibility,
        private readonly ?Visibility $writeVisibility,
        private readonly bool        $isReadonly,
        private readonly bool        $isStatic,
        private readonly ?Node       $type,
        private readonly string      $name,
        private readonly ?Node       $default,
        private readonly array       $hooks,
        private readonly array       $attributeGroups,
        private readonly Span        $nodeSpan,
        private readonly bool        $isAbstract = false,
        private readonly bool        $isFinal = false,
    ) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::Property;
    }
    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [
            ...$this->attributeGroups,
            ...($this->type !== null ? [$this->type] : []),
            ...($this->default !== null ? [$this->default] : []),
            ...$this->hooks,
        ];
    }

    public function visibility(): Visibility
    {
        return $this->visibility;
    }
    public function writeVisibility(): ?Visibility
    {
        return $this->writeVisibility;
    }
    public function isReadonly(): bool
    {
        return $this->isReadonly;
    }
    public function isStatic(): bool
    {
        return $this->isStatic;
    }
    public function isAbstract(): bool
    {
        return $this->isAbstract;
    }
    public function isFinal(): bool
    {
        return $this->isFinal;
    }
    public function type(): ?Node
    {
        return $this->type;
    }
    public function name(): string
    {
        return $this->name;
    }
    public function default_(): ?Node
    {
        return $this->default;
    }
    /** @return list<PropertyHookNode> */
    public function hooks(): array
    {
        return $this->hooks;
    }
    /** @return list<AttributeGroupNode> */
    public function attributeGroups(): array
    {
        return $this->attributeGroups;
    }
    public function isTraditional(): bool
    {
        return $this->hooks === [];
    }

    public function isVirtual(): bool
    {
        return self::hooksAreVirtual($this->hooks, $this->name);
    }

    /**
     * Shared with hooked promoted parameters (ParamNode).
     *
     * @param list<PropertyHookNode> $hooks
     */
    public static function hooksAreVirtual(array $hooks, string $name): bool
    {
        if ($hooks === []) {
            return false;
        }

        foreach ($hooks as $hook) {
            if ($hook->hookKind() === PropertyHookKind::Set && $hook->isShort()) {
                return false;
            }

            $body = $hook->body();

            if ($body !== null && self::referencesBackingStore($body, $name)) {
                return false;
            }
        }

        return true;
    }

    private static function referencesBackingStore(Node $node, string $name): bool
    {
        if ($node instanceof PropertyAccessNode
            && $node->property() === $name
            && $node->object() instanceof VariableNode
            && $node->object()->name() === '$this') {
            return true;
        }

        foreach ($node->children() as $child) {
            if (self::referencesBackingStore($child, $name)) {
                return true;
            }
        }

        return false;
    }
}
