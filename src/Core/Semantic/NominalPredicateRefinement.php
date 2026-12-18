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
 * Example: narrow Child|Other to Child on instanceof Base.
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
