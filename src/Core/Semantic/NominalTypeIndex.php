<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\UseGroupNode;

/**
 * Bounded declaration index and three-valued nominal subtype relation.
 *
 * Preconditions: compiler-valid unconditional declarations from supplied units;
 * missing declarations are unknown, not evidence of non-subtyping. A
 * declaration is indexed under its namespace, braced or not. fromBlock()
 * reads classes, interfaces, imports and `declare` without a body, and
 * returns null for a source with any other statement at the top level;
 * fromLexicalIndex() has no such limit.
 * Thread-safety: immutable.
 * Side effects: none; does not load or execute PHP.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 *
 * $source = '<?php interface Payable {} class Document implements Payable {}'
 *     . ' class Invoice extends Document {}';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 *
 * $index = NominalTypeIndex::fromBlock($ast);
 *
 * assert($index?->isSubtype('Invoice', 'Payable') === true);
 * assert($index->isSubtype('Document', 'Invoice') === false);
 * assert(array_keys($index->classLineage('Invoice') ?? []) === ['invoice', 'document']);
 * ```
 *
 * References: nominal subtyping and PHP namespace imports.
 *
 * @experimental
 */
final readonly class NominalTypeIndex
{
    private const int MAX_DECLARATIONS = 256;
    private const int MAX_DEPTH = 64;
    private const int MAX_WORK = 1024;

    /** @param array<string, NominalDeclaration> $declarations */
    private function __construct(private array $declarations) {}

    public static function fromLexicalIndex(LexicalContextIndex $index): self
    {
        return new self($index->nominals);
    }

    public static function fromBlock(BlockNode $block): ?self
    {
        $declarations = [];
        $statements = $block->statements();

        if (!self::collect(statements: $statements, context: new NominalNameContext(), declarations: $declarations)) {
            return null;
        }

        return new self($declarations);
    }

    /**
     * @param list<Node> $statements
     * @param array<string, NominalDeclaration> $declarations
     */
    private static function collect(array $statements, NominalNameContext $context, array &$declarations): bool
    {
        foreach ($statements as $node) {
            if ($node instanceof NamespaceNode) {
                $context = self::collectSection(node: $node, outer: $context, declarations: $declarations);
            } else {
                $context = self::entry(node: $node, context: $context, declarations: $declarations);
            }

            if ($context === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The context in force after $node: that of the namespace itself after
     * `namespace App;`, whose content follows it in the tree up to the next
     * namespace; the outer one after a braced namespace.
     *
     * @param array<string, NominalDeclaration> $declarations
     */
    private static function collectSection(NamespaceNode $node, NominalNameContext $outer, array &$declarations): ?NominalNameContext
    {
        foreach ($node->statements() as $statement) {
            if ($statement instanceof NamespaceNode) {
                return null;
            }
        }

        $context = new NominalNameContext($node->name() ?? '');

        if (!self::collect(statements: $node->statements(), context: $context, declarations: $declarations)) {
            return null;
        }

        return $node->statements() === [] && $node->attribute('bracedNamespace') !== true ? $context : $outer;
    }

    /** @param array<string, NominalDeclaration> $declarations */
    private static function entry(Node $node, NominalNameContext $context, array &$declarations): ?NominalNameContext
    {
        if ($node instanceof UseNode || $node instanceof UseGroupNode) {
            return self::imports($node, $context);
        }

        if (self::declaresNothing($node)) {
            return $context;
        }

        if (!$node instanceof ClassNode && !$node instanceof InterfaceNode) {
            return null;
        }

        $name = $context->declaredName($node->name());

        if ($node->name() === '' || isset($declarations[$name]) || count($declarations) >= self::MAX_DECLARATIONS) {
            return null;
        }

        $declarations[$name] = new NominalDeclaration(name: $name, node: $node, context: $context);

        return $context;
    }

    /** An empty statement, or a `declare` whose directives apply to what follows it. */
    private static function declaresNothing(Node $node): bool
    {
        return $node instanceof NopNode || ($node instanceof DeclareNode && !$node->hasBody());
    }

    private static function imports(UseNode|UseGroupNode $node, NominalNameContext $context): ?NominalNameContext
    {
        foreach ($node instanceof UseNode ? [$node] : $node->uses() as $use) {
            $context = $context->withImport($use);

            if ($context === null) {
                return null;
            }
        }

        return $context;
    }

    /** @return array<string, NominalDeclaration> */
    public function declarations(): array
    {
        return $this->declarations;
    }

    public function declaration(string $name): ?NominalDeclaration
    {
        return $this->declarations[NominalNameContext::normalize($name)] ?? null;
    }

    /** True: proved; false: complete disjoint hierarchy; null: unresolved. */
    public function isSubtype(string $source, string $target): ?bool
    {
        $target = NominalNameContext::normalize($target);
        if (!isset($this->declarations[$target])) {
            return null;
        }

        $budget = self::MAX_WORK;

        return $this->walk(
            source: NominalNameContext::normalize($source),
            target: $target,
            active: [],
            budget: $budget,
        );
    }

    /** @param array<string, true> $active */
    private function walk(string $source, string $target, array $active, int &$budget): ?bool
    {
        if (--$budget < 0 || isset($active[$source]) || count($active) >= self::MAX_DEPTH) {
            return null;
        }

        $declaration = $this->declaration($source);

        if ($declaration === null) {
            return null;
        }

        if ($source === $target) {
            return true;
        }

        $parents = $declaration->parents();

        return $parents === null ? null : $this->walkParents(
            parents: $parents,
            target: $target,
            active: $active + [$source => true],
            budget: $budget,
        );
    }

    /**
     * @param list<string> $parents
     * @param array<string, true> $active
     */
    private function walkParents(array $parents, string $target, array $active, int &$budget): ?bool
    {
        $complete = true;

        foreach ($parents as $parent) {
            $relation = $this->walk(source: $parent, target: $target, active: $active, budget: $budget);

            if ($relation === true) {
                return true;
            }

            $complete = $complete && $relation !== null;
        }

        return $complete ? false : null;
    }

    /** @return array<string, ClassNode>|null */
    public function classLineage(string $name): ?array
    {
        $lineage = [];

        // Bound the number of traversed edges independently of cycle detection.
        for ($remaining = self::MAX_DEPTH; $remaining > 0; --$remaining) {
            $declaration = $this->declaration($name);

            if ($declaration === null || !$declaration->node instanceof ClassNode) {
                return null;
            }

            if (isset($lineage[$declaration->name])) {
                return null;
            }

            $lineage[$declaration->name] = $declaration->node;

            if ($declaration->node->extends_() === null) {
                return $lineage;
            }

            $parent = $declaration->parentClass();

            if ($parent === null) {
                return null;
            }

            $name = $parent;
        }

        return null;
    }
}
