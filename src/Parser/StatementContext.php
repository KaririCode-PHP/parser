<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

use KaririCode\Parser\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\AST\Decl\ParamNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Token\TokenCursor;

// ── Statement Context ────────────────────────────────────────────────
//
// @internal Callbacks the Pratt expression engine needs from the
// statement layer: closures own real blocks and parameter lists, arrow
// functions own typed parameters, anonymous classes own class bodies.
// In the Zend grammar these are one grammar; the split into two parsers
// (ADR-001) makes the dependency explicit instead of duplicating rules.

interface StatementContext
{
    /** Parses `{ … }` starting at the opening brace. */
    public function parseBlockStatement(TokenCursor $cursor): Node;

    /**
     * Parses `( … )` starting at the opening parenthesis.
     *
     * @return list<ParamNode>
     */
    public function parseParameterList(TokenCursor $cursor): array;

    /** Parses a type declaration (nullable, union, intersection, DNF). */
    public function parseTypeDeclaration(TokenCursor $cursor): Node;

    /** @return list<AttributeGroupNode> zero or more `#[…]` groups */
    public function parseAttributeGroups(TokenCursor $cursor): array;

    /**
     * Parses `{ members }` starting at the opening brace.
     *
     * @return list<Node>
     */
    public function parseClassBody(TokenCursor $cursor): array;
}
