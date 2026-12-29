<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Filters exact object alternatives using a three-valued nominal index.
 *
 * Preconditions: lexical names and supplied declarations are certified.
 * Thread-safety: immutable.
 * Side effects: none; does not autoload classes.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\NominalPredicateRefinement;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\TypeEnvironment;
 *
 * $source = '<?php class Base {} class Child extends Base {} class Other {} $x instanceof Base;';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 * $test = $ast->children()[3]->children()[0];
 * $either = AbstractType::exactObject('Child')->join(AbstractType::exactObject('Other'));
 * $types = TypeEnvironment::empty()->assign('$x', $either);
 *
 * $refinement = new NominalPredicateRefinement(NominalTypeIndex::fromLexicalIndex($classes));
 *
 * assert($refinement->refine($test, $types, truth: true)?->typeOf('$x')->exactClass() === 'child');
 * assert($refinement->refine($test, $types, truth: false)?->typeOf('$x')->exactClass() === 'other');
 * ```
 *
 * References: PHP instanceof and nominal subtyping.
 *
 * @experimental
 */
final readonly class NominalPredicateRefinement
{
    public function __construct(
        private NominalTypeIndex $index,
        private NominalNameContext $names = new NominalNameContext(),
    ) {}

    public function refine(Node $node, TypeEnvironment $input, bool $truth): ?TypeEnvironment
    {
        $children = $node->children();

        if (count($children) !== 2 || !$children[1] instanceof NameNode) {
            return $input->invalidateAliases();
        }

        $name = PhpExpressionTypes::localName($children[0]);
        $target = $this->target($children[1]);

        if ($name === null || $target === null) {
            return $input->invalidateAliases();
        }

        return $input->narrow($name, $this->constraint(type: $input->typeOf($name), target: $target, truth: $truth));
    }

    private function target(NameNode $node): ?string
    {
        if ($node->attribute('parenthesized') === true || in_array(needle: strtolower($node->name()), haystack: ['self', 'parent', 'static'], strict: true)) {
            return null;
        }

        return $this->names->resolve($node->name());
    }

    private function constraint(AbstractType $type, string $target, bool $truth): AbstractType
    {
        $objects = $type->meet(AbstractType::of(Kind::Object_));
        $classes = $objects->exactClasses();
        $result = $truth ? AbstractType::bottom() : $type->meet(PredicateConstraints::complement(AbstractType::of(Kind::Object_)));

        if ($classes === null) {
            return $result->join($objects);
        }

        foreach ($classes as $class) {
            $relation = $this->index->isSubtype($class, $target);

            if ($relation === null || $relation === $truth) {
                $result = $result->join(AbstractType::exactObject($class));
            }
        }

        return $result;
    }
}
