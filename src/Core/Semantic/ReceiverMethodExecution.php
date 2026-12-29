<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Bounded transitive interpretation of methods on the same exact receiver.
 *
 * Preconditions: certified runtime declarations and independent unescaped
 * receiver; no hidden ambient, destructor or reference effects.
 * Thread-safety: one isolated execution per top-level call.
 * Side effects: private work budget and active call stack only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\AbstractType;
 * use KaririCode\Parser\Core\Semantic\DeclaredPropertyResolver;
 * use KaririCode\Parser\Core\Semantic\HeapCell;
 * use KaririCode\Parser\Core\Semantic\HeapFlowState;
 * use KaririCode\Parser\Core\Semantic\HeapRegion;
 * use KaririCode\Parser\Core\Semantic\MethodLookup;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 * use KaririCode\Parser\Core\Semantic\PointsToSet;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodExecution;
 * use KaririCode\Parser\Core\Semantic\ReceiverMethodFrame;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 * use KaririCode\Parser\Enum\HeapRegionKind;
 *
 * $source = '<?php class A { private $x;'
 *     . ' public function open() { $this->mark(); return true; }'
 *     . ' private function mark() { $this->x = 1; } }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $index = NominalTypeIndex::fromBlock($ast);
 * assert($index !== null);
 * $lineage = (new MethodLookup($index))->lineage('a');
 * assert($lineage !== null);
 * $open = (new MethodLookup($index))->select($lineage, 'open');
 * assert($open !== null);
 * $region = new HeapRegion(HeapRegionKind::Object_, 'a.php:1');
 * $state = HeapFlowState::empty()->allocate('$a', AbstractType::exactObject('a'), $region);
 * $frame = new ReceiverMethodFrame(
 *     '$a',
 *     new HeapCell(AbstractType::exactObject('a'), PointsToSet::region($region)),
 *     DeclaredPropertyResolver::fromIndex($index, 'a'),
 *     parameters: [],
 * );
 *
 * $result = (new ReceiverMethodExecution($index))->execute($frame, $open, $state);
 *
 * assert($result?->cell->type->equivalent(AbstractType::of(AbstractTypeKind::True_)) === true);
 * ```
 *
 * References: context-sensitive interprocedural abstract interpretation.
 *
 * @experimental
 */
final class ReceiverMethodExecution
{
    private const int MAX_DEPTH = 16;
    private const int MAX_WORK = 256;

    /** @var array<string, true> */
    private array $active = [];
    private int $remaining = self::MAX_WORK;
    private readonly MethodDispatchResolver $dispatch;

    public function __construct(private readonly NominalTypeIndex $index)
    {
        $this->dispatch = new MethodDispatchResolver($index);
    }

    public function execute(ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        $body = AutomaticFunctionEffects::supportedBody($target->declaration);
        $key = $target->key();

        if ($body === null || !$this->enter($key)) {
            return null;
        }

        try {
            return ControlFlowFunctionEffects::hasConditional($body)
                ? $this->conditional(body: $body, frame: $frame, target: $target, input: $input)
                : $this->interpret(body: $body, frame: $frame, target: $target, input: $input);
        } finally {
            unset($this->active[$key]);
        }
    }

    private function enter(string $key): bool
    {
        if (--$this->remaining < 0 || isset($this->active[$key]) || count($this->active) >= self::MAX_DEPTH) {
            return false;
        }

        $this->active[$key] = true;

        return true;
    }

    private function interpret(BlockNode $body, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        foreach ($body->statements() as $statement) {
            if (--$this->remaining < 0) {
                return null;
            }

            if ($statement instanceof ReturnNode) {
                return $this->finish(frame: $frame, target: $target, input: $input, returned: $statement);
            }

            if ($statement instanceof NopNode) {
                continue;
            }

            $input = $statement instanceof ExpressionStmtNode
                ? $this->statement(node: $statement->expression(), frame: $frame, target: $target, input: $input) : null;

            if ($input === null) {
                return null;
            }
        }

        return $this->finish(frame: $frame, target: $target, input: $input, returned: null);
    }

    private function conditional(BlockNode $body, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        if (!ControlFlowFunctionEffects::conditionalBody($body)) {
            return null;
        }

        $graph = ControlFlowBuilder::build($body);

        return $graph === null ? null : $this->walk(graph: $graph, frame: $frame, target: $target, input: $input);
    }

    private function walk(ControlFlowGraph $graph, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        $pending = [new ReceiverFlowPath(vertex: $graph->entry, state: $input, frame: $frame)];
        $result = null;

        while ($pending !== []) {
            if (--$this->remaining < 0 || count($pending) > 64) {
                return null;
            }

            $path = array_pop($pending);
            $node = $graph->vertices[$path->vertex];

            if ($path->vertex === $graph->exit || $node instanceof ReturnNode) {
                $result = $this->complete(path: $path, target: $target, previous: new ReceiverFlowReturn($node instanceof ReturnNode ? $node : null, $result));

                if ($result === null) {
                    return null;
                }

                continue;
            }

            $next = $this->successors(graph: $graph, path: $path, target: $target);

            if ($next === null) {
                return null;
            }

            array_push($pending, ...$next);
        }

        return $result;
    }

    private function complete(ReceiverFlowPath $path, ResolvedMethod $target, ReceiverFlowReturn $previous): ?FunctionCallResult
    {
        $result = $this->finish(frame: $path->frame, target: $target, input: $path->state, returned: $previous->node);

        if ($result === null || $previous->result === null) {
            return $result;
        }

        return $previous->result->join($result);
    }

    /** @return list<ReceiverFlowPath>|null */
    private function successors(ControlFlowGraph $graph, ReceiverFlowPath $path, ResolvedMethod $target): ?array
    {
        $node = $graph->vertices[$path->vertex];
        $edges = $graph->successors($path->vertex);

        if ($edges === []) {
            return null;
        }

        $state = $node instanceof ExpressionStmtNode
            ? $this->statement(node: $node->expression(), frame: $path->frame, target: $target, input: $path->state) : $path->state;

        if ($state === null) {
            return null;
        }

        $next = [];

        foreach ($edges as $edge) {
            $branch = ReceiverBranchCondition::refine(node: $node, frame: $path->frame, input: $state, kind: $edge['kind']);

            if ($branch === null) {
                return null;
            }

            if ($branch[0] !== null) {
                $next[] = new ReceiverFlowPath(vertex: $edge['to'], state: $state, frame: $branch[0]);
            }
        }

        return $next;
    }

    private function statement(Node $node, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?HeapFlowState
    {
        if ($node instanceof Expr\MethodCallNode || $node instanceof Expr\StaticCallNode) {
            return $this->value(node: $node, frame: $frame, target: $target, input: $input)->state ?? null;
        }

        if (!$node instanceof Expr\AssignNode || $node->operator() !== TokenKind::Assign || !$node->target() instanceof Expr\PropertyAccessNode) {
            return null;
        }

        $value = $this->value(node: $node->value(), frame: $frame, target: $target, input: $input);

        return $value === null ? null : $frame->writeValue(property: $node->target(), value: $value->cell, input: $value->state);
    }

    private function value(?Node $node, ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input): ?FunctionCallResult
    {
        if (--$this->remaining < 0) {
            return null;
        }

        if ($node instanceof Expr\MethodCallNode) {
            return $this->nested(call: $node, frame: $frame, caller: $target, input: $input);
        }

        if ($node instanceof Expr\StaticCallNode) {
            return $this->staticLeaf(call: $node, frame: $frame, caller: $target, input: $input);
        }

        $cell = $frame->value($node, $input);

        return $cell === null ? null : new FunctionCallResult(state: $input, cell: $cell, keys: null, mayThrow: false);
    }

    private function nested(Expr\MethodCallNode $call, ReceiverMethodFrame $frame, ResolvedMethod $caller, HeapFlowState $input): ?FunctionCallResult
    {
        $state = $this->receiverState(call: $call, frame: $frame, caller: $caller, input: $input);
        $context = $this->context($caller);

        if ($state === null || $context === null) {
            return null;
        }

        $target = $this->dispatch->instance(call: $call, receiver: $frame->objectCell()->type, context: $context)?->uniqueImplementation();

        if ($target === null) {
            return null;
        }

        $parameters = ReceiverMethodArguments::captureNested(args: $call->arguments(), method: $target->declaration, frame: $frame, input: $state);

        if ($parameters === null) {
            return null;
        }

        $nested = $frame->forMethod(DeclaredPropertyResolver::fromIndex($this->index, $target->owner), $parameters);

        return $this->execute(frame: $nested, target: $target, input: $state);
    }

    private function receiverState(Expr\MethodCallNode $call, ReceiverMethodFrame $frame, ResolvedMethod $caller, HeapFlowState $input): ?HeapFlowState
    {
        $object = $call->object();

        if (ReceiverMethodFrame::isThis($object)) {
            return $input;
        }

        if (!$object instanceof Expr\MethodCallNode) {
            return null;
        }

        $result = $this->value(node: $object, frame: $frame, target: $caller, input: $input);

        return $result !== null && $result->cell->equivalent($frame->objectCell()) ? $result->state : null;
    }

    private function context(ResolvedMethod $caller): ?MethodDispatchContext
    {
        $owner = $this->index->declaration($caller->owner);

        return $owner === null ? null : new MethodDispatchContext(names: $owner->context, scope: $caller->owner, calledClass: $caller->calledClass);
    }

    private function staticLeaf(Expr\StaticCallNode $call, ReceiverMethodFrame $frame, ResolvedMethod $caller, HeapFlowState $input): ?FunctionCallResult
    {
        $context = $this->context($caller);
        $target = $context === null ? null : $this->dispatch->staticCall($call, $context);

        if ($target === null || isset($this->active[$target->key()])) {
            return null;
        }

        $summary = AutomaticFunctionEffects::infer($target->declaration);
        $parameters = ReceiverMethodArguments::captureNested(args: $call->arguments(), method: $target->declaration, frame: $frame, input: $input);

        if ($summary === null || $summary->mayThrow || $parameters === null) {
            return null;
        }

        return self::staticResult(summary: $summary, parameters: array_values($parameters), input: $input);
    }

    /** @param list<HeapCell> $parameters */
    private static function staticResult(FunctionEffectSummary $summary, array $parameters, HeapFlowState $input): ?FunctionCallResult
    {
        foreach ($summary->parameters as $index => $parameter) {
            if ($parameter->replacement !== null || $parameter->exposes || !$parameters[$index]->type->isSubtypeOf($parameter->accepted)) {
                return null;
            }
        }

        $cell = $summary->returnArgument === null ? new HeapCell($summary->returnType, PointsToSet::nonHeap())
            : ($parameters[$summary->returnArgument] ?? null);

        return $cell === null || !$cell->type->isSubtypeOf($summary->returnType) ? null
            : new FunctionCallResult(state: $input, cell: $cell, keys: null, mayThrow: false);
    }

    private function finish(ReceiverMethodFrame $frame, ResolvedMethod $target, HeapFlowState $input, ?ReturnNode $returned): ?FunctionCallResult
    {
        $node = $returned?->value();
        $result = $this->value(node: $node, frame: $frame, target: $target, input: $input);

        return $result !== null && $this->acceptsReturn(target: $target, cell: $result->cell, explicit: $node !== null) ? $result : null;
    }

    private function acceptsReturn(ResolvedMethod $target, HeapCell $cell, bool $explicit): bool
    {
        $type = $target->declaration->returnType();

        if (!$explicit || !$type instanceof TypeNode) {
            return FunctionSignatureTypes::acceptsReturn(declared: $type, value: $cell->type, explicitValue: $explicit);
        }

        $owner = $this->index->declaration($target->owner);

        return $owner !== null && (new NominalTypeResolver(index: $this->index, owner: $owner, lateStatic: $target->calledClass))->accepts($type, $cell->type);
    }
}
