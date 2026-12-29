<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;

/**
 * Lexical class and receiver facts for a known method body.
 *
 * Preconditions: the declaration is an unconditional named class.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NoDiscardClassContext;
 * use KaririCode\Parser\Core\Semantic\NoDiscardScope;
 *
 * $class = (new PhpParser())->parse('<?php final class Invoice extends Document {}')
 *     ->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $context = NoDiscardClassContext::forClass($class, new NoDiscardScope('App'));
 *
 * assert($context->inMethod(static: false)->exactReceiver() === 'app\invoice');
 * assert($context->inMethod(static: true)->exactReceiver() === null);
 * assert($context->resolveSpecial('parent') === 'app\document');
 * ```
 *
 * References: PHP late static bindings.
 *
 * @experimental
 */
final readonly class NoDiscardClassContext
{
    public function __construct(
        public ClassNode $declaration,
        public string $name,
        public ?string $parent,
        public bool $hasThis = false,
    ) {}

    public static function forClass(ClassNode $node, NoDiscardScope $scope): self
    {
        $parent = $node->extends_();

        return new self(
            declaration: $node,
            name: $scope->declaredFunction($node->name()),
            parent: $parent instanceof NameNode ? $scope->attributeName($parent->name()) : null,
        );
    }

    public function inMethod(bool $static): self
    {
        return new self(declaration: $this->declaration, name: $this->name, parent: $this->parent, hasThis: !$static);
    }

    public function exactReceiver(): ?string
    {
        return $this->hasThis && $this->declaration->isFinal() ? $this->name : null;
    }

    public function resolveSpecial(string $name): ?string
    {
        return match ($name) {
            'self' => $this->name,
            'parent' => $this->parent,
            'static' => $this->declaration->isFinal() ? $this->name : null,
            default => null,
        };
    }
}
