<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr\ExitNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt;
use KaririCode\Parser\Enum\FlowEdgeKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\ResourceBudget;

/**
 * Builds a bounded graph of structured statement-level control.
 *
 * Preconditions: one parsed executable block, not an entire project.
 * Thread-safety: local to one build.
 * Side effects: checks the optional shared resource budget.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\ControlFlowBuilder;
 *
 * $body = (new PhpParser())->parse('<?php if ($paid) { ship(); } else { remind(); }')->ast;
 * assert($body instanceof BlockNode);
 *
 * $graph = ControlFlowBuilder::build($body);
 * assert($graph !== null);
 * assert(in_array($graph->exit, $graph->reachable(), true));
 * assert(count($graph->vertices) > 3);
 * ```
 *
 * References: structured control-flow graphs.
 *
 * @experimental
 */
final class ControlFlowBuilder
{
    /** @var list<Node|null> */
    private array $vertices = [null, null];

    /** @var array<int, list<array{to: int, kind: FlowEdgeKind}>> */
    private array $edges = [];

    private bool $supported = true;

    private int $depth = 0;

    private int $work = 0;

    private FlowRegion $region;

    private const int ENTRY = 0;

    private const int EXIT = 1;

    private const int MAX_DEPTH = 256;

    private const int MAX_WORK = 20000;

    private function __construct(private readonly ?ResourceBudget $budget)
    {
        $this->region = new FlowRegion(self::EXIT, self::EXIT);
    }

    public static function build(Stmt\BlockNode $body, ?ResourceBudget $budget = null): ?ControlFlowGraph
    {
        $builder = new self($budget);
        $start = $builder->statement(node: $body, next: self::EXIT, loop: []);
        $builder->connect(from: self::ENTRY, to: $start, kind: FlowEdgeKind::Next);

        return $builder->supported
            ? new ControlFlowGraph(entry: self::ENTRY, exit: self::EXIT, vertices: $builder->vertices, edges: $builder->edges)
            : null;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function statement(Node $node, int $next, array $loop): int
    {
        $this->budget?->checkpoint($node->span());

        if (!$this->supported || ++$this->work > self::MAX_WORK) {
            return $this->unsupported($next);
        }

        if (++$this->depth > self::MAX_DEPTH) {
            --$this->depth;

            return $this->unsupported($next);
        }

        try {
            return $this->dispatch(node: $node, next: $next, loop: $loop);
        } finally {
            --$this->depth;
        }
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function dispatch(Node $node, int $next, array $loop): int
    {
        return match (true) {
            $node instanceof Stmt\BlockNode => $this->sequence(nodes: $node->statements(), next: $next, loop: $loop),
            $node instanceof Stmt\IfNode => $this->conditional(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\WhileNode, $node instanceof Stmt\DoWhileNode => $this->whileLoop(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\ForStmtNode => $this->forLoop(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\ForEachNode => $this->foreachLoop(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\TryCatchNode => $this->tryStatement(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\SwitchNode => $this->switchStatement(node: $node, next: $next, loop: $loop),
            $node instanceof Stmt\BreakNode, $node instanceof Stmt\ContinueNode => $this->loopTransfer(node: $node, next: $next, loop: $loop),
            default => $this->simple($node, $next),
        };
    }

    /**
     * @param list<Node> $nodes
     * @param list<array{break: int, continue: int}> $loop
     */
    private function sequence(array $nodes, int $next, array $loop): int
    {
        // Every statement consumes at least one work unit. Reject an
        // impossible sequence before copying or walking its entire list.
        if (count($nodes) > self::MAX_WORK - $this->work) {
            return $this->unsupported($next);
        }

        foreach (array_reverse($nodes) as $node) {
            if (!$this->supported) {
                break;
            }

            $next = $this->statement(node: $node, next: $next, loop: $loop);
        }

        return $next;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function conditional(Stmt\IfNode $node, int $next, array $loop): int
    {
        $else = $node->elseBranch();
        $false = $else === null ? $next : $this->statement(node: $else, next: $next, loop: $loop);

        foreach (array_reverse($node->elseIfClauses()) as $clause) {
            if (!$clause instanceof Stmt\IfNode) {
                return $this->unsupported($next);
            }

            $false = $this->branch(node: $clause, next: $next, false: $false, loop: $loop);
        }

        return $this->branch(node: $node, next: $next, false: $false, loop: $loop);
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function branch(Stmt\IfNode $node, int $next, int $false, array $loop): int
    {
        $true = $this->statement(node: $node->thenBranch(), next: $next, loop: $loop);

        return $this->decision(condition: $node->condition(), true: $true, false: $false);
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function whileLoop(Stmt\WhileNode|Stmt\DoWhileNode $node, int $next, array $loop): int
    {
        $condition = $this->vertex($node->condition());
        $body = $this->statement(node: $node->body(), next: $condition, loop: [...$loop, ['break' => $next, 'continue' => $condition]]);
        $this->connect(from: $condition, to: $body, kind: FlowEdgeKind::TrueBranch);
        $this->connect(from: $condition, to: $next, kind: FlowEdgeKind::FalseBranch);

        return $node instanceof Stmt\DoWhileNode ? $body : $condition;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function forLoop(Stmt\ForStmtNode $node, int $next, array $loop): int
    {
        $conditions = $node->condition();
        $last = array_pop($conditions);
        $decision = $this->vertex($last);
        $condition = $this->expressions($conditions, $decision);
        $step = $this->expressions($node->step(), $condition);
        $body = $this->statement(node: $node->body(), next: $step, loop: [...$loop, ['break' => $next, 'continue' => $step]]);
        $this->connect(from: $decision, to: $body, kind: FlowEdgeKind::TrueBranch);

        if ($last !== null) {
            $this->connect(from: $decision, to: $next, kind: FlowEdgeKind::FalseBranch);
        }

        return $this->expressions($node->init(), $condition);
    }

    /** @param list<Node> $nodes */
    private function expressions(array $nodes, int $next): int
    {
        // Each expression needs its own vertex, even in a comma-list.
        if (count($nodes) > self::MAX_WORK - count($this->vertices)) {
            return $this->unsupported($next);
        }

        foreach (array_reverse($nodes) as $node) {
            if (!$this->supported) {
                break;
            }

            $next = $this->linear(node: $node, next: $next, kind: FlowEdgeKind::Next);
        }

        return $next;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function foreachLoop(Stmt\ForEachNode $node, int $next, array $loop): int
    {
        // The foreach vertex represents advancing the iterator and binding
        // the key/value on the Iterate edge, not evaluating its iterable again.
        $iteration = $this->vertex($node);
        $body = $this->statement(node: $node->body(), next: $iteration, loop: [...$loop, ['break' => $next, 'continue' => $iteration]]);
        $this->connect(from: $iteration, to: $body, kind: FlowEdgeKind::Iterate);
        $this->connect(from: $iteration, to: $next, kind: FlowEdgeKind::Exhausted);

        return $this->linear(node: $node->iterable(), next: $iteration, kind: FlowEdgeKind::Next);
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function switchStatement(Stmt\SwitchNode $node, int $next, array $loop): int
    {
        $targets = $this->caseBodies(node: $node, next: $next, loop: [...$loop, ['break' => $next, 'continue' => $next]]);
        if (!$this->supported) {
            return $next;
        }

        $fallback = $this->defaultTarget(targets: $targets, next: $next);

        foreach (array_reverse($targets) as [$case, $body]) {
            $test = $case->test();

            if ($test !== null) {
                $fallback = $this->caseDecision(test: $test, match: $body, miss: $fallback);
            }
        }

        return $this->linear(node: $node->discriminant(), next: $fallback, kind: FlowEdgeKind::Next);
    }

    /**
     * @param list<array{break: int, continue: int}> $loop
     * @return list<array{Stmt\SwitchCaseNode, int}>
     */
    private function caseBodies(Stmt\SwitchNode $node, int $next, array $loop): array
    {
        $targets = [];
        $cases = $node->cases();

        // Empty case bodies still require a visit and a dispatch target.
        if (count($cases) > self::MAX_WORK - $this->work) {
            $this->unsupported($next);

            return [];
        }

        foreach (array_reverse($cases) as $case) {
            if (!$this->supported || ++$this->work > self::MAX_WORK) {
                $this->unsupported($next);

                break;
            }

            $this->budget?->checkpoint($case->span());
            $next = $this->sequence(nodes: $case->body(), next: $next, loop: $loop);
            $targets[] = [$case, $next];
        }

        return array_reverse($targets);
    }

    /** @param list<array{Stmt\SwitchCaseNode, int}> $targets */
    private function defaultTarget(array $targets, int $next): int
    {
        $default = null;

        foreach ($targets as [$case, $body]) {
            if ($case->isDefault()) {
                if ($default !== null) {
                    return $this->unsupported($next);
                }

                $default = $body;
            }
        }

        return $default ?? $next;
    }

    private function caseDecision(Node $test, int $match, int $miss): int
    {
        $vertex = $this->vertex($test);
        $this->connect(from: $vertex, to: $match, kind: FlowEdgeKind::CaseMatch);
        $this->connect(from: $vertex, to: $miss, kind: FlowEdgeKind::CaseMiss);

        return $vertex;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function loopTransfer(Stmt\BreakNode|Stmt\ContinueNode $node, int $next, array $loop): int
    {
        $level = self::transferLevel($node->expression());

        if ($level === null) {
            return $this->unsupported($next);
        }

        $offset = count($loop) - $level;
        $target = $offset >= 0 ? ($loop[$offset] ?? null) : null;

        if ($target === null) {
            return $this->unsupported($next);
        }

        return $node instanceof Stmt\BreakNode
            ? $this->linear(node: $node, next: $target['break'], kind: FlowEdgeKind::Break_)
            : $this->linear(node: $node, next: $target['continue'], kind: FlowEdgeKind::Continue_);
    }

    /** @return positive-int|null */
    private static function transferLevel(?Node $node): ?int
    {
        if ($node === null) {
            return 1;
        }

        if (!$node instanceof LiteralNode || $node->literalKind() !== TokenKind::LiteralInteger) {
            return null;
        }

        $value = $node->value();

        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }

        $level = (int) $value;

        return $level > 0 ? $level : null;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function tryStatement(Stmt\TryCatchNode $node, int $next, array $loop): int
    {
        $finally = $node->finallyBlock();

        if ($finally === null && $node->catchClauses() === []) {
            return $this->unsupported($next);
        }

        if ($finally !== null && !$finally instanceof Stmt\FinallyNode) {
            return $this->unsupported($next);
        }

        [$next, $region, $loop] = $this->finallyRoutes(finally: $finally, next: $next, loop: $loop);
        $handler = $this->catchDispatch(node: $node, next: $next, loop: $loop, region: $region);
        $tryRegion = new FlowRegion(returnTo: $region->returnTo, throwTo: $handler, implicitExceptions: true);

        return $this->inRegion(node: $node->tryBlock(), next: $next, loop: $loop, region: $tryRegion);
    }

    /**
     * @param list<array{break: int, continue: int}> $loop
     * @return array{int, FlowRegion, list<array{break: int, continue: int}>}
     */
    private function finallyRoutes(?Stmt\FinallyNode $finally, int $next, array $loop): array
    {
        $outer = $this->region;

        if ($finally === null) {
            return [$next, new FlowRegion(returnTo: $outer->returnTo, throwTo: $outer->throwTo, implicitExceptions: true), $loop];
        }

        $cache = [];
        $normal = $this->finallyTarget(finally: $finally, target: $next, cache: $cache);
        $return = $this->finallyTarget(finally: $finally, target: $outer->returnTo, cache: $cache);
        $throw = $this->finallyTarget(finally: $finally, target: $outer->throwTo, cache: $cache);

        return [$normal, new FlowRegion(returnTo: $return, throwTo: $throw, implicitExceptions: true), $this->finallyLoopTargets(finally: $finally, loop: $loop, cache: $cache)];
    }

    /**
     * @param list<array{break: int, continue: int}> $loop
     * @param array<int, int> $cache
     * @return list<array{break: int, continue: int}>
     */
    private function finallyLoopTargets(Stmt\FinallyNode $finally, array $loop, array &$cache): array
    {
        $targets = [];

        foreach ($loop as $target) {
            $targets[] = [
                'break' => $this->finallyTarget(finally: $finally, target: $target['break'], cache: $cache),
                'continue' => $this->finallyTarget(finally: $finally, target: $target['continue'], cache: $cache),
            ];
        }

        return $targets;
    }

    /** @param array<int, int> $cache */
    private function finallyTarget(Stmt\FinallyNode $finally, int $target, array &$cache): int
    {
        if (isset($cache[$target])) {
            return $cache[$target];
        }

        if (!$this->supported || ++$this->work > self::MAX_WORK) {
            return $this->unsupported($target);
        }

        $outer = $this->region;
        $region = new FlowRegion(returnTo: $outer->returnTo, throwTo: $outer->throwTo, implicitExceptions: true);
        // PHP forbids jumping from finally to an enclosing loop. Loops
        // declared inside this finally receive their own targets.
        $body = $this->inRegion(node: $finally->body(), next: $target, loop: [], region: $region);
        $entry = $this->vertex($finally, false);
        $this->connect(from: $entry, to: $body, kind: FlowEdgeKind::FinallyEnter);

        return $cache[$target] = $entry;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function catchDispatch(Stmt\TryCatchNode $node, int $next, array $loop, FlowRegion $region): int
    {
        $handler = $region->throwTo;

        foreach (array_reverse($node->catchClauses()) as $catch) {
            if (!$catch instanceof Stmt\CatchNode) {
                return $this->unsupported($next);
            }

            $body = $this->inRegion(node: $catch->body(), next: $next, loop: $loop, region: $region);
            $entry = $this->vertex($catch, false);
            $this->connect(from: $entry, to: $body, kind: FlowEdgeKind::CatchMatch);
            $this->connect(from: $entry, to: $handler, kind: FlowEdgeKind::CatchMiss);
            $handler = $entry;
        }

        return $handler;
    }

    /** @param list<array{break: int, continue: int}> $loop */
    private function inRegion(Node $node, int $next, array $loop, FlowRegion $region): int
    {
        $outer = $this->region;
        $this->region = $region;

        try {
            return $this->statement(node: $node, next: $next, loop: $loop);
        } finally {
            $this->region = $outer;
        }
    }

    private static function mayThrow(?Node $node): bool
    {
        return match (true) {
            $node === null, $node instanceof Stmt\NopNode,
            $node instanceof Stmt\BreakNode, $node instanceof Stmt\ContinueNode,
            $node instanceof Stmt\InlineHtmlNode => false,
            $node instanceof Stmt\ReturnNode => $node->value() !== null,
            default => true,
        };
    }

    private function simple(Node $node, int $next): int
    {
        return match (true) {
            $node instanceof Stmt\ReturnNode => $this->linear(node: $node, next: $this->region->returnTo, kind: FlowEdgeKind::Return_),
            $node instanceof Stmt\ThrowNode => $this->linear(node: $node, next: $this->region->throwTo, kind: FlowEdgeKind::Throw_),
            $node instanceof Stmt\ExpressionStmtNode => $this->expressionStatement($node, $next),
            $node instanceof Stmt\EchoNode, $node instanceof Stmt\NopNode,
            $node instanceof Stmt\UnsetNode, $node instanceof Stmt\GlobalNode,
            $node instanceof Stmt\StaticVarNode, $node instanceof Stmt\InlineHtmlNode,
            $node instanceof Stmt\HaltCompilerNode
                => $this->linear(node: $node, next: $next, kind: FlowEdgeKind::Next),
            default => $this->unsupported($next),
        };
    }

    private function expressionStatement(Stmt\ExpressionStmtNode $node, int $next): int
    {
        return $node->expression() instanceof ExitNode
            ? $this->linear(node: $node, next: self::EXIT, kind: FlowEdgeKind::Exit_)
            : $this->linear(node: $node, next: $next, kind: FlowEdgeKind::Next);
    }

    private function decision(Node $condition, int $true, int $false): int
    {
        $vertex = $this->vertex($condition);
        $this->connect(from: $vertex, to: $true, kind: FlowEdgeKind::TrueBranch);
        $this->connect(from: $vertex, to: $false, kind: FlowEdgeKind::FalseBranch);

        return $vertex;
    }

    private function linear(Node $node, int $next, FlowEdgeKind $kind): int
    {
        $vertex = $this->vertex($node);
        $this->connect(from: $vertex, to: $next, kind: $kind);

        return $vertex;
    }

    private function vertex(?Node $node, bool $exceptional = true): int
    {
        if ($node !== null) {
            $this->budget?->checkpoint($node->span());
        }

        $id = count($this->vertices);

        if ($id >= self::MAX_WORK) {
            return $this->unsupported(self::EXIT);
        }

        $this->vertices[] = $node;

        if ($exceptional && $this->region->implicitExceptions && self::mayThrow($node)) {
            $this->connect(from: $id, to: $this->region->throwTo, kind: FlowEdgeKind::Exception);
        }

        return $id;
    }

    private function connect(int $from, int $to, FlowEdgeKind $kind): void
    {
        $this->edges[$from][] = ['to' => $to, 'kind' => $kind];
    }

    private function unsupported(int $next): int
    {
        $this->supported = false;

        return $next;
    }
}
