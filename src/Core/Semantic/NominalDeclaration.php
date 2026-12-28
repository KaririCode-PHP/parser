<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;

/**
 * A canonical class or interface declaration with its lexical context.
 *
 * Preconditions: name is fully qualified and normalized.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\ClassNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NominalDeclaration;
 * use KaririCode\Parser\Core\Semantic\NominalNameContext;
 *
 * $source = '<?php class Invoice extends Document implements Payable {}';
 * $class = (new PhpParser())->parse($source)->ast?->children()[0];
 * assert($class instanceof ClassNode);
 *
 * $declaration = new NominalDeclaration('app\invoice', $class, new NominalNameContext('App'));
 *
 * assert($declaration->parentClass() === 'app\document');
 * assert($declaration->parents() === ['app\document', 'app\payable']);
 * ```
 *
 * References: PHP class and interface inheritance.
 *
 * @experimental
 */
final readonly class NominalDeclaration
{
    public function __construct(
        public string $name,
        public ClassNode|InterfaceNode $node,
        public NominalNameContext $context,
    ) {}

    public function parentClass(): ?string
    {
        $parent = $this->node instanceof ClassNode ? $this->node->extends_() : null;

        return $parent instanceof NameNode ? $this->context->resolve($parent->name()) : null;
    }

    /** @return list<string>|null */
    public function parents(): ?array
    {
        $nodes = $this->node instanceof InterfaceNode ? $this->node->extends_() : $this->node->implements_();

        $parent = $this->node instanceof ClassNode ? $this->node->extends_() : null;

        if ($parent !== null) {
            $nodes = [$parent, ...$nodes];
        }

        if (count($nodes) > 64) {
            return null;
        }

        $parents = [];

        foreach ($nodes as $node) {
            $name = $node instanceof NameNode ? $this->context->resolve($node->name()) : null;

            if ($name === null || $name === '') {
                return null;
            }

            $parents[] = $name;
        }

        return $parents;
    }
}
