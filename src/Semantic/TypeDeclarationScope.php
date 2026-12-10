<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\Semantic\Inheritance\NameScope;
use KaririCode\Parser\ValueObject\SemanticContext;

/**
 * Lexical declaration context, including relative class names known to Zend.
 *
 * Preconditions: imports precede their uses.
 * Thread-safety: local to a type-check pass.
 * Side effects: none.
 * Example: PHP 8.5+ resolves self in named class methods.
 * References: Zend/zend_compile.c, zend_compile_single_typename().
 *
 * @internal
 */
final readonly class TypeDeclarationScope
{
    /**
     * @param int                     $classScope    a TypeDeclarationRules::SCOPE_* value
     * @param array{?string, ?string} $relativeNames self and parent
     */
    public function __construct(
        public int $classScope,
        public SemanticContext $context,
        public ?NameScope $names,
        public array $relativeNames,
    ) {}
}
