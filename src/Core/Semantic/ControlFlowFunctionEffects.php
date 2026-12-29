<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\AST\Stmt\IfNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\AST\Stmt\ReturnNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\FlowEdgeKind;

/**
 * Bounded CFG path inference for acyclic conditional function bodies.
 *
 * Preconditions: the caller certifies compiler-valid loaded declarations;
 * simple initialized scalar conditions and supported summaries only.
 * Thread-safety: immutable configuration.
 * Side effects: none; unsupported paths discard the whole summary.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Decl\FunctionNode;
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ControlFlowFunctionEffects;
 * use KaririCode\Parser\Core\Semantic\FunctionInferenceFrame;
 * use KaririCode\Parser\Core\Semantic\TransitiveFunctionEffects;
 * use KaririCode\Parser\Enum\AbstractTypeKind;
 *
 * $code = '<?php function label(bool $paid) { if ($paid) { return "paid"; } return 0; }';
 * $function = (new PhpParser())->parse($code)->ast?->children()[0];
 * assert($function instanceof FunctionNode);
 * $body = $function->body();
 * $frame = FunctionInferenceFrame::fromParameters($function->params());
 * assert($body instanceof BlockNode && $frame !== null);
 *
 * $effects = new ControlFlowFunctionEffects(new TransitiveFunctionEffects([]));
 * $type = $effects->infer($function, $body, $frame)?->returnType;
 * assert($type?->contains(AbstractTypeKind::String_) && $type->contains(AbstractTypeKind::Integer));
 * ```
 *
 * References: control-flow graphs and path-sensitive abstract interpretation.
 *
 * @experimental
 */
final readonly class ControlFlowFunctionEffects
{
    private const int MAX_WORK = 512;
    private const int MAX_PENDING = 64;

    public function __construct(private TransitiveFunctionEffects $calls) {}

    public function infer(FunctionNode|MethodNode $function, BlockNode $body, FunctionInferenceFrame $initial): ?FunctionEffectSummary
    {
        if (!self::conditionalBody($body) || !self::hasConditional($body)) {
            return null;
        }

        $graph = ControlFlowBuilder::build($body);

        return $graph === null ? null : $this->walk(function: $function, graph: $graph, initial: $initial);
    }

    /**
     * Reject structured constructs other than blocks and if/elseif/else.
     * Expressions are checked by the symbolic transfer, not by this scan.
     */
    public static function conditionalBody(Node $node): bool
    {
        if ($node instanceof BlockNode) {
            foreach ($node->statements() as $statement) {
                if (!self::conditionalBody($statement)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof IfNode) {
            return self::conditionalBranches($node);
        }

        return $node instanceof ExpressionStmtNode || $node instanceof ReturnNode || $node instanceof NopNode;
    }

    public static function hasConditional(BlockNode $body): bool
    {
        foreach ($body->statements() as $statement) {
            if ($statement instanceof IfNode || ($statement instanceof BlockNode && self::hasConditional($statement))) {
                return true;
            }
        }

        return false;
    }

    private static function conditionalBranches(IfNode $node): bool
    {
        foreach ([$node->thenBranch(), ...$node->elseIfClauses(), $node->elseBranch()] as $branch) {
            if ($branch !== null && !self::conditionalBody($branch)) {
                return false;
            }
        }

        return true;
    }

    private function walk(FunctionNode|MethodNode $function, ControlFlowGraph $graph, FunctionInferenceFrame $initial): ?FunctionEffectSummary
    {
        $pending = [new FunctionFlowPath($graph->entry, $initial)];
        $summary = null;
        $budget = self::MAX_WORK;

        while ($pending !== []) {
            if (--$budget < 0 || count($pending) > self::MAX_PENDING) {
                return null;
            }

            $path = array_pop($pending);
            $node = $graph->vertices[$path->vertex];

            if ($path->vertex === $graph->exit || $node instanceof ReturnNode) {
                $summary = $this->complete(function: $function, path: $path, node: $node instanceof ReturnNode ? $node : null, previous: $summary);

                if ($summary === null) {
                    return null;
                }

                continue;
            }

            $next = $this->successors(graph: $graph, path: $path, node: $node);

            if ($next === null) {
                return null;
            }

            array_push($pending, ...$next);
        }

        return $summary;
    }

    private function complete(FunctionNode|MethodNode $function, FunctionFlowPath $path, ?ReturnNode $node, ?FunctionEffectSummary $previous): ?FunctionEffectSummary
    {
        $result = AutomaticFunctionEffects::returnValue(function: $function, frame: $path->frame, returned: $node, calls: $this->calls);

        if ($result === null) {
            return null;
        }

        $summary = $result[0]->pathSummary($result[1]);

        return $summary === null || $previous === null ? $summary : FunctionSummaryJoin::merge($previous, $summary);
    }

    /** @return list<FunctionFlowPath>|null */
    private function successors(ControlFlowGraph $graph, FunctionFlowPath $path, ?Node $node): ?array
    {
        $edges = $graph->successors($path->vertex);

        if ($edges === []) {
            return null;
        }

        $frame = $this->transfer($node, $path->frame);

        if ($frame === null) {
            return null;
        }

        $next = [];

        foreach ($edges as $edge) {
            $frames = $this->branch(node: $node, frame: $frame, kind: $edge['kind']);

            if ($frames === null) {
                return null;
            }

            if ($frames === []) {
                continue;
            }

            $advanced = $path->advance($edge['to'], $frames[0]);

            if ($advanced === null) {
                return null;
            }

            $next[] = $advanced;
        }

        return $next;
    }

    private function transfer(?Node $node, FunctionInferenceFrame $frame): ?FunctionInferenceFrame
    {
        return $node instanceof ExpressionStmtNode
            ? AutomaticFunctionEffects::statement(statement: $node, frame: $frame, calls: $this->calls) : $frame;
    }

    /** @return list<FunctionInferenceFrame>|null */
    private function branch(?Node $node, FunctionInferenceFrame $frame, FlowEdgeKind $kind): ?array
    {
        if ($this->calls->specializes() && $node !== null && ($kind === FlowEdgeKind::TrueBranch || $kind === FlowEdgeKind::FalseBranch)) {
            return SymbolicPredicateRefinement::branch(node: $node, frame: $frame, truth: $kind === FlowEdgeKind::TrueBranch);
        }

        $allowed = self::allowed(node: $node, frame: $frame, kind: $kind);

        return $allowed === null ? null : ($allowed ? [$frame] : []);
    }

    private static function allowed(?Node $node, FunctionInferenceFrame $frame, FlowEdgeKind $kind): ?bool
    {
        if ($kind === FlowEdgeKind::Next) {
            return $node === null || $node instanceof NopNode || $node instanceof ExpressionStmtNode ? true : null;
        }

        if ($node === null || ($kind !== FlowEdgeKind::TrueBranch && $kind !== FlowEdgeKind::FalseBranch)) {
            return null;
        }

        $value = $frame->value($node);

        if ($value === null || !FunctionParameterEffect::scalar($value->type)) {
            return null;
        }

        return self::branchPossible($value->type, $kind);
    }

    private static function branchPossible(AbstractType $type, FlowEdgeKind $kind): bool
    {
        if ($type->isSubtypeOf(AbstractType::of(Kind::True_))) {
            return $kind === FlowEdgeKind::TrueBranch;
        }

        if ($type->isSubtypeOf(AbstractType::of(Kind::False_, Kind::Null_))) {
            return $kind === FlowEdgeKind::FalseBranch;
        }

        return true;
    }
}
