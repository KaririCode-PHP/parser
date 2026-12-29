<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Comment;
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
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $ast = (new PhpParser())->parse("<?php\n// Prints the total.\necho \$total;")->ast;
 * assert($ast !== null);
 *
 * $echo = $ast->children()[0];
 * assert($echo->kind() === NodeKind::Echo_ && $echo->span()->start->line === 3);
 * assert($echo->comments()[0]->text === '// Prints the total.');
 *
 * $marked = $echo->withAttribute('reviewed', true);
 * assert($marked->attribute('reviewed') === true && $echo->attribute('reviewed') === null);
 * ```
 *
 * References: ADR-001, ADR-009; SPEC-003. ARFA 1.3 P1: immutable state.
 *
 * @api
 */
abstract class Node
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    abstract public function kind(): NodeKind;

    abstract public function span(): Span;

    /**
     * The source this node takes as an operand: from the outermost `(`
     * around it to the matching `)` when it is written in parentheses (the
     * `parenthesizedSpan` attribute), span() otherwise. A parenthesized
     * expression keeps its own span; a node built on it covers the
     * parentheses, as nikic/php-parser positions it, so the span of
     * `(new A)->m()` slices the whole call (ADR-001 amendment).
     */
    public function extent(): Span
    {
        if ($this->attributes !== [] && isset($this->attributes['parenthesizedSpan'])) {
            /** @var Span */
            return $this->attributes['parenthesizedSpan'];
        }

        return $this->span();
    }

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
        /** @var mixed $group Psalm reports MixedAssignment for each element of the bag's list, which the loop narrows by instanceof (E-077). */
        foreach ($groups as $group) {
            if ($group instanceof AttributeGroupNode) {
                $result[] = $group;
            }
        }

        return $result;
    }

    /**
     * Comments attached to this node, in source order: those between the
     * previous token and the node's first token, then those between its
     * attribute groups and its first keyword. The parser attaches them to
     * statements, to the first node of a class member declaration, to
     * parameters, property hooks and switch cases (ADR-015). It stores each
     * as an entry — start offset, text, line, column — built into a Comment
     * here; a `comments` attribute may also hold Comment values.
     *
     * @return list<Comment>
     */
    public function comments(): array
    {
        $comments = $this->attribute('comments');

        if (!\is_array($comments)) {
            return [];
        }

        $result = [];
        /** @var mixed $comment Psalm reports MixedAssignment for each element of the bag's list, which the loop narrows by instanceof (E-077). */
        foreach ($comments as $comment) {
            if ($comment instanceof Comment) {
                $result[] = $comment;

                continue;
            }

            [$offset, $text, $line, $column] = \is_array($comment) ? $comment + [null, null, null, null] : [null, null, null, null];

            if (\is_int($offset) && \is_string($text) && \is_int($line) && \is_int($column)) {
                $result[] = new Comment(text: $text, line: $line, column: $column, offset: $offset);
            }
        }

        return $result;
    }

    /** The last doc comment of comments(), the one PHP binds to a declaration; null if none. */
    public function docComment(): ?Comment
    {
        $comments = $this->comments();

        for ($i = \count($comments) - 1; $i >= 0; --$i) {
            if ($comments[$i]->isDoc()) {
                return $comments[$i];
            }
        }

        return null;
    }

    public function withAttribute(string $key, mixed $value): static
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;

        return $clone;
    }
}
