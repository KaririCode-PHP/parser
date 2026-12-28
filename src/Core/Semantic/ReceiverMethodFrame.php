<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Captured receiver and scalar parameters for one method transfer.
 *
 * Preconditions: exact unique unescaped receiver; no hidden references or
 * ambient/destructor effects. Property access uses the method's lexical scope.
 * Thread-safety: immutable.
 * Side effects: none; returns new abstract states.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodFrame;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $ast = (new PhpParser())->parse('<?php class Order {}')->ast;
 * assert($ast instanceof BlockNode);
 * $properties = DeclaredPropertyResolver::fromGlobalBlock($ast);
 * assert($properties !== null);
 * $object = new HeapCell(AbstractType::exactObject('Order'), PointsToSet::unknown());
 * $integer = AbstractType::of(AbstractTypeKind::Integer);
 *
 * $frame = new ReceiverMethodFrame('$order', $object, $properties, parameters: [
 *     '$qty' => new HeapCell($integer, PointsToSet::nonHeap()),
 * ]);
 *
 * assert($frame->hasParameter('$qty') && $frame->parameterTypes()->typeOf('$qty') === $integer);
 * assert($frame->objectCell() === $object);
 * ```
 *
 * References: field-sensitive abstract interpretation.
 *
 * @experimental
 */
final readonly class ReceiverMethodFrame
{
    /** @param array<string, HeapCell> $parameters */
    public function __construct(
        private string $receiver,
        private HeapCell $object,
        private DeclaredPropertyResolver $properties,
        private array $parameters,
    ) {}

    public function parameterTypes(): TypeEnvironment
    {
        $types = TypeEnvironment::empty();

        foreach ($this->parameters as $name => $cell) {
            $types = $types->assign($name, $cell->type);
        }

        return $types;
    }

    public function hasParameter(string $name): bool
    {
        return isset($this->parameters[$name]);
    }

    public function withParameterTypes(TypeEnvironment $types): self
    {
        $parameters = [];

        foreach ($this->parameters as $name => $cell) {
            $parameters[$name] = new HeapCell($types->typeOf($name), $cell->points);
        }

        return $this->forMethod($this->properties, $parameters);
    }

    public function objectCell(): HeapCell
    {
        return $this->object;
    }

    /** @param array<string, HeapCell> $parameters */
    public function forMethod(DeclaredPropertyResolver $properties, array $parameters): self
    {
        return new self(receiver: $this->receiver, object: $this->object, properties: $properties, parameters: $parameters);
    }

    public function value(?Node $node, HeapFlowState $input): ?HeapCell
    {
        if ($node === null) {
            return new HeapCell(AbstractType::of(Kind::Null_), PointsToSet::nonHeap());
        }

        if (self::isThis($node)) {
            return $this->object;
        }

        if ($node instanceof Expr\PropertyAccessNode) {
            return $this->read($node, $input);
        }

        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            return $this->parameters[$name] ?? null;
        }

        return self::literal($node);
    }

    private static function literal(Node $node): ?HeapCell
    {
        if (!$node instanceof Expr\LiteralNode) {
            return null;
        }

        if ($node->literalKind() === TokenKind::LiteralString && !str_starts_with($node->value(), "'")) {
            return null;
        }

        $type = (new PhpExpressionTypes())->evaluate($node, TypeEnvironment::empty());

        return FunctionParameterEffect::scalar($type) ? new HeapCell($type, PointsToSet::nonHeap()) : null;
    }

    public function write(Expr\AssignNode $node, HeapFlowState $input): ?HeapFlowState
    {
        $property = $node->target();

        if ($node->operator() !== TokenKind::Assign || !$property instanceof Expr\PropertyAccessNode) {
            return null;
        }

        $value = $this->value($node->value(), $input);

        return $value === null ? null : $this->writeValue(property: $property, value: $value, input: $input);
    }

    public function writeValue(Expr\PropertyAccessNode $property, HeapCell $value, HeapFlowState $input): ?HeapFlowState
    {
        $resolved = $this->resolve($property);

        if ($resolved === null || !FunctionParameterEffect::scalar($value->type) || !$resolved->allowsWrite($value->type)) {
            return null;
        }

        $location = $this->location($property, $resolved);

        if ($location === null || $input->hasPropertyReference($location)) {
            return null;
        }

        $state = $input->writeProperty(receiver: $this->receiver, location: $location, type: $value->type, value: $value->points);

        return $state->isInvalidated() ? null : $state;
    }

    private function read(Expr\PropertyAccessNode $node, HeapFlowState $input): ?HeapCell
    {
        $resolved = $this->resolve($node);
        $location = $resolved === null ? null : $this->location($node, $resolved);

        if ($location === null || $input->hasPropertyReference($location)) {
            return null;
        }

        $type = $input->heap->read($location);

        return FunctionParameterEffect::scalar($type) ? new HeapCell($type, $input->heap->readPoints($location)) : null;
    }

    private function resolve(Expr\PropertyAccessNode $node): ?ResolvedProperty
    {
        return self::isThis($node->object()) ? $this->properties->resolve($node, $this->object->type) : null;
    }

    private function location(Expr\PropertyAccessNode $node, ResolvedProperty $property): ?MemoryLocation
    {
        $region = $this->object->points->singletonRegion();

        return $region === null ? null : MemoryLocation::property(region: $region, name: $node->property(), declaringClass: $property->owner);
    }

    public static function isThis(Node $node): bool
    {
        return $node instanceof Expr\VariableNode && $node->nameExpression() === null && $node->name() === '$this';
    }
}
