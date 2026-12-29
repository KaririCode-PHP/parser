<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Node;

/**
 * Proves a restricted constructor-free allocation from loaded declarations.
 *
 * Preconditions: compiler-valid loaded classes; no ambient runtime rebinding,
 * callbacks or resource exhaustion. Defaults requiring evaluation are denied.
 * Thread-safety: immutable configuration.
 * Side effects: none; never performs allocation or autoload.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Expr\NewNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\MethodDispatchContext;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\ReceiverAllocationProof;
 *
 * $source = '<?php class Cart {} class Order { function __construct(int $id) {} }'
 *     . ' new Cart(); new Order(7);';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 * $cart = $ast->children()[2]->children()[0];
 * $order = $ast->children()[3]->children()[0];
 * assert($cart instanceof NewNode && $order instanceof NewNode);
 *
 * $index = NominalTypeIndex::fromLexicalIndex($classes);
 * $proof = new ReceiverAllocationProof($index, new MethodDispatchContext());
 *
 * assert($proof->resolve($cart) === 'cart');
 * assert($proof->resolve($order) === null && $proof->constructorClass($order) === 'order');
 * ```
 *
 * References: PHP allocation and nominal class resolution.
 *
 * @experimental
 */
final readonly class ReceiverAllocationProof
{
    public function __construct(
        private NominalTypeIndex $index,
        private MethodDispatchContext $context,
    ) {}

    public function resolve(NewNode $node): ?string
    {
        return $node->arguments() === [] ? $this->candidate($node, false) : null;
    }

    public function constructorClass(NewNode $node): ?string
    {
        return $this->candidate($node, true);
    }

    private function candidate(NewNode $node, bool $allowConstructor): ?string
    {
        $name = $node->class_();

        if (!$name instanceof NameNode || $name->attribute('parenthesized') === true) {
            return null;
        }

        $class = $this->className($name->name());

        if ($class === null) {
            return null;
        }

        $lineage = $this->index->classLineage($class);

        if ($lineage === null || $lineage[$class]->isAbstract()) {
            return null;
        }

        foreach ($lineage as $declaration) {
            if (!self::members($declaration->members(), $allowConstructor)) {
                return null;
            }
        }

        return $class;
    }

    private function className(string $name): ?string
    {
        return match (strtolower($name)) {
            'self' => $this->context->scope,
            'parent' => $this->context->scope === null ? null : $this->index->declaration($this->context->scope)?->parentClass(),
            'static' => $this->context->calledClass,
            default => $this->context->names->resolve($name),
        };
    }

    /** @param list<Node> $members */
    private static function members(array $members, bool $allowConstructor): bool
    {
        if (count($members) > 256) {
            return false;
        }

        foreach ($members as $member) {
            if (!self::member($member, $allowConstructor)) {
                return false;
            }
        }

        return true;
    }

    private static function member(Node $member, bool $allowConstructor): bool
    {
        if ($member instanceof MethodNode) {
            $name = strtolower($member->name());

            return $name !== '__destruct' && ($allowConstructor || $name !== '__construct');
        }

        return $member instanceof PropertyNode && $member->isTraditional() && $member->default_() === null;
    }
}
