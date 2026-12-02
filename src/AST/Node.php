<?php

declare(strict_types=1);

namespace KaririCode\Parser\AST;

use KaririCode\Parser\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

// ── Abstract AST Node ────────────────────────────────────────────────
//
// ARFA 1.3 P1: all nodes are immutable after construction.
// Every node carries a Span for IDE source-mapping and a NodeKind
// discriminator. The withAttribute() method returns a clone for
// annotations (type info, symbol bindings).

/**
 * The base of every node of the syntax tree: a NodeKind discriminator, the
 * span of source it covers, its children in source order and an attribute
 * bag for annotations such as resolved names or types.
 *
 * Preconditions: subclasses are built by the parser, or by tools that keep
 * spans consistent with the source they describe.
 *
 * Thread-safety: nodes are immutable; withAttribute() returns an annotated
 * copy and leaves the original untouched.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $ast = (new PhpParser())->parse('<?php echo $title;')->ast;
 *     $echo = $ast?->children()[0]; // EchoNode, kind() === NodeKind::Echo_
 *
 * References: ADR-001, ADR-009; SPEC-003. ARFA 1.3 P1: immutable state.
 */
abstract class Node
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    abstract public function kind(): NodeKind;

    abstract public function span(): Span;

    /** @return list<Node> */
    abstract public function children(): array;

    public function attribute(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    /**
     * Syntax attribute groups attached by the parser to callable expressions
     * and property hooks. Other annotations are not structural children.
     *
     * @return list<AttributeGroupNode>
     */
    public function syntaxAttributeGroups(): array
    {
        $groups = $this->attribute('attributeGroups');

        if (!\is_array($groups)) {
            return [];
        }

        $result = [];
        /** @var mixed $group */
        foreach ($groups as $group) {
            if ($group instanceof AttributeGroupNode) {
                $result[] = $group;
            }
        }

        return $result;
    }

    public function withAttribute(string $key, mixed $value): static
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;

        return $clone;
    }
}
