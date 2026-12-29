<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Contract\DataFlowDomain;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Opt-in heap-aware transfer for a restricted PHP statement subset.
 *
 * Preconditions: initially independent locals, initially local fresh allocation sites,
 * no hidden destructor or ambient effects; policy certifies ordinary writes.
 * Thread-safety: immutable configuration.
 * Side effects: invokes proof callbacks; unsupported operations invalidate.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
 * use KaririCode\Parser\Core\Semantic\DataFlowSolver;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\PhpHeapTransfer;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $ast = (new PhpParser())->parse('<?php $qty = 2; $copy = $qty;')->ast;
 * assert($ast instanceof BlockNode);
 * $graph = ControlFlowBuilder::build($ast);
 * assert($graph !== null);
 *
 * $transfer = new PhpHeapTransfer('checkout.php');
 * $states = DataFlowSolver::solve($graph, $transfer, HeapFlowState::empty());
 * $exit = $states[$graph->exit] ?? null;
 *
 * assert($exit instanceof HeapFlowState);
 * assert($exit->types->typeOf('$copy')->equivalent(AbstractType::of(AbstractTypeKind::Integer)));
 * ```
 *
 * References: forward abstract interpretation with allocation-site regions.
 *
 * @implements DataFlowDomain<HeapFlowState>
 *
 * @experimental
 */
final readonly class PhpHeapTransfer implements DataFlowDomain
{
    private PhpArrayValues $arrayValues;

    private PhpArrayPresence $arrayPresence;

    public function __construct(
        private string $scopeId,
        private HeapTransferPolicy $policy = new HeapTransferPolicy(),
        private PhpExpressionTypes $expressions = new PhpExpressionTypes(),
        private bool $trackLocalReferences = false,
    ) {
        $this->arrayValues = new PhpArrayValues($this->expressions);
        $this->arrayPresence = new PhpArrayPresence($this->arrayValues, $this->policy);
    }

    #[\Override]
    public function transfer(?Node $node, object $input, FlowEdgeKind $edge): ?object
    {
        if ($input->isInvalidated()) {
            return $input->invalidate();
        }

        if ($node === null || self::preservesState($edge)) {
            return $input;
        }

        return match ($edge) {
            FlowEdgeKind::TrueBranch, FlowEdgeKind::FalseBranch => $this->condition(node: $node, input: $input, edge: $edge),
            FlowEdgeKind::Next => $this->statement($node, $input),
            FlowEdgeKind::Return_ => $this->returnValue($node, $input),
            FlowEdgeKind::Exception => $this->callException($node, $input),
            default => $input->invalidate(),
        };
    }

    #[\Override]
    public function join(object $left, object $right): object
    {
        return $left->join($right);
    }

    #[\Override]
    public function equivalent(object $left, object $right): bool
    {
        return $left->equivalent($right);
    }

    private static function preservesState(FlowEdgeKind $edge): bool
    {
        return match ($edge) {
            FlowEdgeKind::Break_, FlowEdgeKind::Continue_,
            FlowEdgeKind::FinallyEnter, FlowEdgeKind::CatchMiss => true,
            default => false,
        };
    }

    private function condition(Node $node, HeapFlowState $input, FlowEdgeKind $edge): ?HeapFlowState
    {
        $presence = $this->arrayPresence;

        if ($presence->recognizes($node)) {
            return $presence->refine(node: $node, input: $input, truth: $edge === FlowEdgeKind::TrueBranch);
        }

        $types = (new PhpTypeTransfer(expressions: $this->expressions, predicates: $this->policy->predicateRefiner()))->transfer(node: $node, input: $input->types, edge: $edge);

        return $types === null ? null : $input->withTypes($types);
    }

    private function statement(Node $node, HeapFlowState $input): HeapFlowState
    {
        if ($node instanceof Stmt\NopNode) {
            return $input;
        }

        if ($this->trackLocalReferences && $node instanceof Stmt\UnsetNode) {
            return $this->detachLocals($node, $input);
        }

        $expression = $node instanceof Stmt\ExpressionStmtNode ? $node->expression() : $node;

        $call = self::asCall($expression);

        if ($call !== null) {
            return $this->call($call, $input)->state ?? $input->invalidate();
        }

        if (!$expression instanceof Expr\AssignNode || $expression->operator() !== TokenKind::Assign) {
            return $input->invalidate();
        }

        return $this->assignment($expression, $input);
    }

    private function assignment(Expr\AssignNode $node, HeapFlowState $input): HeapFlowState
    {
        $target = PhpExpressionTypes::localName($node->target());
        $value = $node->value();

        if ($value instanceof Expr\UnaryNode && $value->operator() === TokenKind::Ampersand) {
            return $this->referenceAssignment(target: $node->target(), value: $value, input: $input);
        }

        return $this->valueAssignment(node: $node, target: $target, input: $input);
    }

    private function referenceAssignment(Node $target, Expr\UnaryNode $value, HeapFlowState $input): HeapFlowState
    {
        if (!$this->trackLocalReferences) {
            return $input->invalidate();
        }

        $left = $this->prepareReference($target, $input);

        if ($left === null) {
            return $input->invalidate();
        }

        $right = $this->prepareReference($value->operand(), $left[0]);

        return $right === null ? $input->invalidate() : $right[0]->bindReference($left[1], $right[1]);
    }

    /** @return array{HeapFlowState, string}|null */
    private function prepareReference(Node $node, HeapFlowState $input): ?array
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            return [$input, $name];
        }

        if ($node instanceof Expr\ArrayAccessNode) {
            return $this->prepareArrayReference($node, $input);
        }

        if (!$node instanceof Expr\PropertyAccessNode) {
            return null;
        }

        $location = $this->referenceLocation($node, $input);

        return $location === null ? null : [
            $input->registerReferenceProperty($location),
            ReferenceSlot::heapStorageName($location),
        ];
    }

    /** @return array{HeapFlowState, string}|null */
    private function prepareArrayReference(Expr\ArrayAccessNode $node, HeapFlowState $input): ?array
    {
        $access = $this->arrayValues->accessPath($node, $input);

        if ($access === null) {
            return null;
        }

        [$name, $path] = $access;

        return [$input->registerReferencePath($name, $path), ReferenceSlot::arrayPathStorageName($name, $path)];
    }

    private function referenceLocation(Expr\PropertyAccessNode $node, HeapFlowState $input): ?MemoryLocation
    {
        if ($node->isNullSafe() || $node->nameExpression() !== null) {
            return null;
        }

        $receiver = PhpExpressionTypes::localName($node->object());

        if ($receiver === null) {
            return null;
        }

        $region = $input->points->uniqueObjectRegion($receiver);
        $owner = $this->policy->referenceOwner($node, $input->types->typeOf($receiver));

        if ($region === null || $owner === null || ltrim($owner, '\\') === '') {
            return null;
        }

        $location = MemoryLocation::property(region: $region, name: $node->property(), declaringClass: $owner);

        return $this->policy->usesDeclaredProperties() && $input->heap->read($location)->isUnknown()
            ? null : $location;
    }

    private function detachLocals(Stmt\UnsetNode $node, HeapFlowState $input): HeapFlowState
    {
        foreach ($node->variables() as $variable) {
            if ($variable instanceof Expr\ArrayAccessNode) {
                $access = $this->arrayValues->accessPath($variable, $input);

                if ($access === null) {
                    return $input->invalidate();
                }

                [$name, $path] = $access;
                $input = $input->detachArrayPath($name, $path);

                continue;
            }

            $name = PhpExpressionTypes::localName($variable);

            if ($name === null) {
                return $input->invalidate();
            }

            $input = $input->detachReference($name);
        }

        return $input;
    }

    private function valueAssignment(Expr\AssignNode $node, ?string $target, HeapFlowState $input): HeapFlowState
    {
        $value = $node->value();

        $call = self::asCall($value);

        if ($target !== null && $call !== null) {
            $result = $this->call($call, $input);

            return $result === null ? $input->invalidate() : $result->state->assignCell(name: $target, cell: $result->cell, keys: $result->keys);
        }

        if ($target !== null && $value instanceof Expr\ArrayLiteralNode) {
            return $this->assignArray(target: $target, value: $value, input: $input);
        }

        if ($target !== null && $value instanceof Expr\ArrayAccessNode) {
            return $this->arrayRead(target: $target, node: $value, input: $input);
        }

        if ($node->target() instanceof Expr\ArrayAccessNode) {
            return $this->arrayWrite($node, $input);
        }

        return $this->ordinaryAssignment(node: $node, target: $target, input: $input);
    }

    private function ordinaryAssignment(Expr\AssignNode $node, ?string $target, HeapFlowState $input): HeapFlowState
    {
        $value = $node->value();

        if ($target !== null && $value instanceof Expr\NewNode) {
            return $this->allocate(target: $target, value: $value, input: $input);
        }

        if ($target !== null && $value instanceof Expr\PropertyAccessNode) {
            return $this->propertyRead(target: $target, node: $value, input: $input);
        }

        if (!self::simpleValue($value)) {
            return $input->invalidate();
        }

        if ($target !== null) {
            $source = PhpExpressionTypes::localName($value);
            $snapshot = self::arrayOf($value, $input);

            if ($source !== null && $snapshot !== null && $snapshot->hasReferences()) {
                return $this->copyTrackedArray(target: $target, source: $source, input: $input);
            }

            return $input->assignCell(
                name: $target,
                cell: new HeapCell(
                    type: $this->expressions->evaluate($value, $input->types),
                    points: self::points($value, $input),
                    array: $snapshot,
                ),
                keys: $this->arrayValues->keys($value, $input),
            );
        }

        return $this->propertyWrite($node, $input);
    }

    private function copyTrackedArray(string $target, string $source, HeapFlowState $input): HeapFlowState
    {
        return $this->trackLocalReferences ? $input->copyReferenceArray($target, $source) : $input->invalidate();
    }

    private function assignArray(string $target, Expr\ArrayLiteralNode $value, HeapFlowState $input): HeapFlowState
    {
        $values = $this->arrayValues;
        $snapshot = $values->literal($value, $input);

        if ($snapshot !== null) {
            return self::storeArray(name: $target, snapshot: $snapshot, input: $input);
        }

        $evaluated = (new PhpSequentialArrayLiteral($values, $this->policy))->evaluate($value, $input);

        if ($evaluated !== null) {
            return self::storeArray(name: $target, snapshot: $evaluated[1], input: $evaluated[0]);
        }

        $plan = (new PhpReferenceArrayLiteral($values))->plan($value, $input);

        if ($plan === null) {
            $unpacked = (new PhpArrayUnpacking($values))->plan(target: $target, node: $value, input: $input);

            return $unpacked === null ? $input->invalidate() : $this->assignMixedUnpack(target: $target, plan: $unpacked, input: $input);
        }

        if (!$this->trackLocalReferences && $plan->entries !== []) {
            return $input->invalidate();
        }

        return $plan->explicitEntries === []
            ? $input->assignReferenceLiteral($target, $plan)
            : $this->assignExplicitLiteral(target: $target, plan: $plan, input: $input);
    }

    private function assignExplicitLiteral(string $target, ReferenceLiteralPlan $plan, HeapFlowState $input): HeapFlowState
    {
        if (!$this->trackLocalReferences) {
            return $input->invalidate();
        }

        $mixed = $plan->entries !== [] || $plan->snapshot->hasNestedValues();
        $resolved = $this->resolveLiteralSources(target: $target, entries: $plan->explicitEntries, input: $input, mixed: $mixed);

        return $resolved === null ? $input->invalidate() : $resolved[0]->assignExplicitReferenceLiteral(
            target: $target,
            plan: $plan,
            sources: $resolved[1],
        );
    }

    private function assignMixedUnpack(string $target, ArrayUnpackPlan $plan, HeapFlowState $input): HeapFlowState
    {
        if (!$this->trackLocalReferences && ($plan->references !== [] || $plan->entries !== [] || $plan->explicitEntries !== [])) {
            return $input->invalidate();
        }

        $resolved = $this->resolveLiteralSources(
            target: $target,
            entries: array_values($plan->explicitEntries),
            input: $input,
            mixed: true,
        );

        return $resolved === null ? $input->invalidate() : $resolved[0]->assignUnpackedLiteral(
            target: $target,
            plan: $plan,
            explicitSources: $resolved[1],
        );
    }

    /**
     * @param list<ExplicitReferenceLiteralEntry> $entries
     * @return array{HeapFlowState, list<string>}|null
     */
    private function resolveLiteralSources(string $target, array $entries, HeapFlowState $input, bool $mixed): ?array
    {
        $sources = [];

        foreach ($entries as $entry) {
            if ($mixed && !$this->stableLiteralReference($entry->operand, $input)) {
                return null;
            }

            $resolved = $this->prepareLiteralReference(target: $target, operand: $entry->operand, input: $input);

            if ($resolved === null) {
                return null;
            }

            [$input, $slot] = $resolved;
            $sources[] = $slot;
        }

        return [$input, $sources];
    }

    /** An offset must already have a live cell before mixed evaluation. */
    private function stableLiteralReference(Node $operand, HeapFlowState $input): bool
    {
        if (!$operand instanceof Expr\ArrayAccessNode) {
            return true;
        }

        $access = $this->arrayValues->accessPath($operand, $input);

        if ($access === null) {
            return false;
        }

        [$owner, $path] = $access;
        $slot = ReferenceSlot::arrayPathStorageName($owner, $path);
        $aliases = $input->types->aliasRelations();

        return ($input->arrays->valueOf($owner)?->hasReferenceSlot($slot) ?? false)
            && count($aliases->definiteWriteTargets($slot)) > 1
            && count($aliases->definiteWriteTargets($slot)) === count($aliases->affectedByWrite($slot));
    }

    /** @return array{HeapFlowState, string}|null */
    private function prepareLiteralReference(string $target, Node $operand, HeapFlowState $input): ?array
    {
        if ($operand instanceof Expr\PropertyAccessNode && PhpExpressionTypes::localName($operand->object()) === $target) {
            return null;
        }

        $resolved = $this->prepareReference($operand, $input);

        if ($resolved === null || $resolved[1] === $target || $resolved[0]->isInvalidated()) {
            return null;
        }

        return $resolved;
    }

    private function arrayRead(string $target, Expr\ArrayAccessNode $node, HeapFlowState $input): HeapFlowState
    {
        $access = $this->arrayValues->accessPath($node, $input);

        if ($access === null) {
            $cell = $this->arrayValues->cell($node, $input);

            return $cell === null ? $input->invalidate() : $input->assign(
                name: $target,
                type: $cell->type,
                value: $cell->points,
                array: $cell->array,
            );
        }

        [$name, $path] = $access;
        $snapshot = $input->arrays->valueOf($name);
        if ($snapshot === null) {
            return $input->invalidate();
        }

        $cell = $snapshot->readPath($path);

        if ($cell === null) {
            return $input->invalidate();
        }

        if ($cell->type->contains(Kind::Array_) && $snapshot->hasReferences()) {
            if (!$this->trackLocalReferences && $snapshot->projectSubarray($path)?->hasReferences() !== false) {
                return $input->invalidate();
            }

            return $input->extractReferenceSubarray(target: $target, source: $name, path: $path);
        }

        return $input->assign(
            name: $target,
            type: $cell->type,
            value: $cell->points,
            array: $cell->array,
        );
    }

    private function arrayWrite(Expr\AssignNode $node, HeapFlowState $input): HeapFlowState
    {
        $target = $node->target();

        if (!$target instanceof Expr\ArrayAccessNode) {
            return $input->invalidate();
        }

        $values = $this->arrayValues;
        $access = $values->accessPath($target, $input);

        if ($access === null) {
            return $this->weakArrayWrite(node: $node, target: $target, input: $input, values: $values);
        }

        [$name, $path] = $access;
        $source = $values->referenceArraySource($node->value(), $input);

        if ($source !== null) {
            if (!$this->trackLocalReferences) {
                return $input->invalidate();
            }

            return $input->insertReferenceArray(target: $name, path: $path, source: $source[0], sourcePath: $source[1]);
        }

        $cell = $values->cell($node->value(), $input);

        return $cell === null ? $input->invalidate() : self::writeArrayCell(name: $name, path: $path, cell: $cell, input: $input);
    }

    private function weakArrayWrite(Expr\AssignNode $node, Expr\ArrayAccessNode $target, HeapFlowState $input, PhpArrayValues $values): HeapFlowState
    {
        $access = $values->finiteAccess($target, $input);
        $cell = $values->cell($node->value(), $input);

        if ($cell === null) {
            return $input->invalidate();
        }

        if ($access === null) {
            return $this->openArrayWrite(target: $target, cell: $cell, input: $input);
        }

        [$name, $keys] = $access;
        $snapshot = $input->arrays->valueOf($name);

        if ($snapshot === null || $snapshot->hasReferences()
            || count($input->types->aliasRelations()->affectedByWrite($name)) !== 1) {
            return $input->invalidate();
        }

        $updated = $snapshot->writeCandidates($keys, $cell);

        return $updated === null ? $input->invalidate() : self::storeArray(name: $name, snapshot: $updated, input: $input);
    }

    private function openArrayWrite(Expr\ArrayAccessNode $target, HeapCell $cell, HeapFlowState $input): HeapFlowState
    {
        $name = PhpExpressionTypes::localName($target->array());
        $index = $target->index();
        $keyName = $index === null ? null : PhpExpressionTypes::localName($index);

        if ($name === null || $keyName === null) {
            return $input->invalidate();
        }

        $keyType = $input->types->typeOf($keyName);

        if (!$keyType->isSubtypeOf(AbstractType::of(Kind::Integer, Kind::String_))
            || $keyType->isBottom() || !$input->types->typeOf($name)->equivalent(AbstractType::of(Kind::Array_))
            || count($input->types->aliasRelations()->affectedByWrite($name)) !== 1) {
            return $input->invalidate();
        }

        $updated = $input->arrays->valueOf($name)?->writeUnknown($cell, !$keyType->contains(Kind::String_));

        return $updated === null ? $input->invalidate() : self::storeArray(name: $name, snapshot: $updated, input: $input);
    }

    /** @param non-empty-list<int|string> $path */
    private static function writeArrayCell(string $name, array $path, HeapCell $cell, HeapFlowState $input): HeapFlowState
    {

        if (count($path) === 1) {
            return $input->writeArrayElement(name: $name, key: $path[0], cell: $cell);
        }

        $snapshot = $input->arrays->valueOf($name);

        if ($snapshot?->hasReferences() ?? false) {
            return $input->writeReferencePath(name: $name, path: $path, cell: $cell);
        }

        $updated = $snapshot?->writePath($path, $cell);

        return $updated === null ? $input->invalidate() : self::storeArray(name: $name, snapshot: $updated, input: $input);
    }

    private static function storeArray(string $name, ArraySnapshot $snapshot, HeapFlowState $input): HeapFlowState
    {
        return $input->assign(
            name: $name,
            type: AbstractType::of(Kind::Array_),
            value: PointsToSet::unknown(),
            array: $snapshot,
        );
    }

    private static function arrayOf(Node $node, HeapFlowState $input): ?ArraySnapshot
    {
        $name = PhpExpressionTypes::localName($node);

        return $name === null ? null : $input->arrays->valueOf($name);
    }

    private function allocate(string $target, Expr\NewNode $value, HeapFlowState $input): HeapFlowState
    {
        $class = $this->policy->allocationClass($value);
        $region = new HeapRegion(HeapRegionKind::Object_, $this->scopeId . ':' . $value->span()->startOffset);

        if ($class === null || ltrim($class, '\\') === '') {
            return $this->policy->construct(node: $value, input: $input, target: $target, region: $region) ?? $input->invalidate();
        }

        return $input->allocate(name: $target, type: AbstractType::exactObject($class), region: $region);
    }

    private function propertyRead(string $target, Expr\PropertyAccessNode $node, HeapFlowState $input): HeapFlowState
    {
        $location = $this->readLocation($node, $input);

        if ($location === null || $input->escapes->mayEscape($location->region)) {
            return $input->invalidate();
        }

        if ($this->policy->usesDeclaredProperties() && $input->heap->read($location)->isUnknown()) {
            return $input->invalidate();
        }

        return $input->assign(
            name: $target,
            type: $input->heap->read($location),
            value: $input->heap->readPoints($location),
        );
    }

    private function readLocation(Expr\PropertyAccessNode $node, HeapFlowState $input): ?MemoryLocation
    {
        if ($node->isNullSafe() || $node->nameExpression() !== null) {
            return null;
        }

        $receiver = PhpExpressionTypes::localName($node->object());

        if ($receiver === null) {
            return null;
        }

        $region = $input->points->pointsTo($receiver)->singletonRegion();

        if ($region === null || $region->kind !== HeapRegionKind::Object_) {
            return null;
        }

        $owner = $this->policy->readOwner($node, $input->types->typeOf($receiver));

        return $owner === null || ltrim($owner, '\\') === ''
            ? null : MemoryLocation::property(region: $region, name: $node->property(), declaringClass: $owner);
    }

    private function propertyWrite(Expr\AssignNode $node, HeapFlowState $input): HeapFlowState
    {
        $target = $node->target();

        if (!$target instanceof Expr\PropertyAccessNode || $target->isNullSafe() || $target->nameExpression() !== null) {
            return $input->invalidate();
        }

        $receiver = PhpExpressionTypes::localName($target->object());

        if ($receiver === null) {
            return $input->invalidate();
        }

        $region = $input->points->pointsTo($receiver)->singletonRegion();

        if ($region === null || $region->kind !== HeapRegionKind::Object_) {
            return $input->invalidate();
        }

        return $this->resolvedWrite(node: $target, receiver: $receiver, value: $node->value(), input: $input);
    }

    private function resolvedWrite(Expr\PropertyAccessNode $node, string $receiver, Node $value, HeapFlowState $input): HeapFlowState
    {
        $region = $input->points->pointsTo($receiver)->singletonRegion();
        $type = $this->expressions->evaluate($value, $input->types);
        $owner = $this->policy->propertyOwner(node: $node, receiver: $input->types->typeOf($receiver), value: $type);

        if ($region === null || $owner === null || ltrim($owner, '\\') === '') {
            return $input->invalidate();
        }

        $location = MemoryLocation::property(region: $region, name: $node->property(), declaringClass: $owner);

        return $input->writeProperty(receiver: $receiver, location: $location, type: $type, value: self::points($value, $input));
    }

    private function returnValue(Node $node, HeapFlowState $input): HeapFlowState
    {
        if (!$node instanceof Stmt\ReturnNode) {
            return $input->invalidate();
        }

        $value = $node->value();

        if ($value === null) {
            return $input;
        }

        $call = self::asCall($value);

        if ($call !== null) {
            $result = $this->call($call, $input);

            return $result === null ? $input->invalidate() : $result->state->expose($result->cell->array?->containedPoints() ?? $result->cell->points);
        }

        $array = self::arrayOf($value, $input);

        if ($array !== null) {
            return !$array->hasReferences() ? $input->expose($array->containedPoints()) : $input->invalidate();
        }

        return self::simpleValue($value) ? $input->expose(self::points($value, $input)) : $input->invalidate();
    }

    private function call(Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode $node, HeapFlowState $input): ?FunctionCallResult
    {
        $effects = new PhpFunctionEffects($this->policy, $this->arrayValues);

        return $node instanceof Expr\FunctionCallNode ? $effects->evaluate($node, $input)
            : (new PhpMethodEffects($this->policy, $effects))->evaluate($node, $input);
    }

    private function callException(Node $node, HeapFlowState $input): ?HeapFlowState
    {
        $call = self::directCall($node);
        $result = $call === null ? null : $this->call($call, $input);

        return $result !== null && !$result->mayThrow ? null : $input->invalidate();
    }

    private static function directCall(Node $node): Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|null
    {
        $expression = match (true) {
            $node instanceof Stmt\ExpressionStmtNode => $node->expression(),
            $node instanceof Stmt\ReturnNode => $node->value(),
            default => $node,
        };

        if ($expression instanceof Expr\AssignNode && $expression->operator() === TokenKind::Assign
            && PhpExpressionTypes::localName($expression->target()) !== null) {
            $expression = $expression->value();
        }

        return self::asCall($expression);
    }

    private static function asCall(?Node $node): Expr\FunctionCallNode|Expr\MethodCallNode|Expr\StaticCallNode|null
    {
        return $node instanceof Expr\FunctionCallNode || $node instanceof Expr\MethodCallNode || $node instanceof Expr\StaticCallNode
            ? $node : null;
    }

    private static function simpleValue(Node $node): bool
    {
        if (PhpExpressionTypes::localName($node) !== null) {
            return true;
        }

        if (!$node instanceof Expr\LiteralNode) {
            return false;
        }

        return match ($node->literalKind()) {
            TokenKind::KwNull, TokenKind::KwTrue, TokenKind::KwFalse,
            TokenKind::LiteralInteger, TokenKind::LiteralFloat, TokenKind::LiteralString => true,
            default => false,
        };
    }

    private static function points(Node $node, HeapFlowState $input): PointsToSet
    {
        $name = PhpExpressionTypes::localName($node);

        if ($name !== null) {
            return $input->points->pointsTo($name);
        }

        return $node instanceof Expr\LiteralNode ? PointsToSet::nonHeap() : PointsToSet::unknown();
    }
}
