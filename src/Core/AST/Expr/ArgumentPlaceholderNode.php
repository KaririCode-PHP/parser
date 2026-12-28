<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\AST\Expr;

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\ValueObject\Span;

/**
 * The single required parameter placeholder in a PHP 8.6 partial application.
 *
 * Preconditions: parsed only in an argument position.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\ArgumentPlaceholderNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\NodeKind;
 *
 * $code = '<?php $pad = str_pad(?, 10);';
 * $expression = (new PhpParser())->parse($code)->ast?->children()[0]->children()[0];
 * $node = $expression?->children()[1]->children()[1];
 *
 * assert($node instanceof ArgumentPlaceholderNode);
 * assert($node->kind() === NodeKind::ArgumentPlaceholder);
 * ```
 *
 * References: PHP 8.6 partial function application; ADR-001.
 *
 * @api
 */
final class ArgumentPlaceholderNode extends Node
{
    public function __construct(private readonly Span $nodeSpan) {}

    #[\Override]
    public function kind(): NodeKind
    {
        return NodeKind::ArgumentPlaceholder;
    }

    #[\Override]
    public function span(): Span
    {
        return $this->nodeSpan;
    }

    #[\Override]
    public function children(): array
    {
        return [];
    }
}
