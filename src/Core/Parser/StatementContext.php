<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Token\TokenCursor;

/**
 * Gives the Pratt engine the statement rules expressions contain: blocks
 * and parameter lists for closures, typed parameters for arrow functions,
 * attribute groups, and class bodies for anonymous classes.
 *
 * Preconditions: the cursor stands on the construct's first token.
 *
 * Thread-safety: that of the implementation; PhpParser parses one source at
 * a time.
 *
 * Side effects: advances the cursor; reports diagnostics to the parse's bag.
 *
 * Example:
 *
 *     $body = $context->parseBlockStatement($cursor);
 *
 * References: ADR-001 (one grammar, two parsers). ARFA 1.3 P1: rules shared,
 * not duplicated.
 *
 * @internal
 */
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
