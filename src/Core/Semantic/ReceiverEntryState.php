<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;

/**
 * Initial parameter facts that do not mistake nominal bounds for exact classes.
 *
 * Preconditions: ordinary invocation of compiler-valid loaded declarations.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\LexicalContextIndex;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\ReceiverEntryState;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $source = '<?php final class Money {} function charge(Money $amount, int $times) {}';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $classes = LexicalContextIndex::fromBlock($ast);
 * assert($classes !== null);
 *
 * $state = ReceiverEntryState::build(
 *     $classes->callables['charge'],
 *     NominalTypeIndex::fromLexicalIndex($classes),
 * );
 *
 * assert($state?->types->typeOf('$amount')->exactClass() === 'money');
 * assert($state->types->typeOf('$times')->equivalent(AbstractType::of(AbstractTypeKind::Integer)));
 * ```
 *
 * References: PHP parameter types and open-world nominal analysis.
 *
 * @experimental
 */
final class ReceiverEntryState
{
    public static function build(CallGraphCallable $caller, NominalTypeIndex $index): ?HeapFlowState
    {
        $params = $caller->node->params();

        if (count($params) > 16) {
            return null;
        }

        $state = HeapFlowState::empty();

        foreach ($params as $param) {
            if ($param->isByRef() || $param->isVariadic() || $param->isPromoted() || $param->default_() !== null) {
                return null;
            }

            $type = self::type(node: $param->type(), caller: $caller, index: $index);
            $points = FunctionParameterEffect::scalar($type) ? PointsToSet::nonHeap() : PointsToSet::unknown();
            $state = $state->assign(name: '$' . $param->name(), type: $type, value: $points);
        }

        return $state;
    }

    private static function type(?Node $node, CallGraphCallable $caller, NominalTypeIndex $index): AbstractType
    {
        $builtin = FunctionSignatureTypes::resolve($node);

        if ($builtin !== null) {
            return $builtin;
        }

        if (!$node instanceof TypeNode || $node->isUnion() || $node->isIntersection()) {
            return AbstractType::unknown();
        }

        $name = self::nominalName(node: $node, caller: $caller, index: $index);
        $declaration = $name === null ? null : $index->declaration($name);

        if ($declaration === null || !$declaration->node instanceof ClassNode || !$declaration->node->isFinal()) {
            return AbstractType::unknown();
        }

        $type = AbstractType::exactObject($declaration->name);

        return $node->isNullable() ? $type->join(AbstractType::of(Kind::Null_)) : $type;
    }

    private static function nominalName(TypeNode $node, CallGraphCallable $caller, NominalTypeIndex $index): ?string
    {
        $scope = $caller->context->scope;

        return match (strtolower($node->name())) {
            'self' => $scope,
            'parent' => $scope === null ? null : $index->declaration($scope)?->parentClass(),
            'static' => null,
            default => $caller->context->names->resolve($node->name()),
        };
    }
}
