<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Expr;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\AST\Stmt\ExpressionStmtNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\ValueObject\Diagnostic;

/**
 * Opt-in NoDiscard diagnostics for exhaustively resolved flow call sites.
 *
 * Preconditions: compiler-valid loaded same-unit declarations, PHP 8.5 target
 * and the receiver inference proof obligations. Never infer NoDiscard from purity.
 * Thread-safety: stateless.
 * Side effects: adds only warnings not already present at the same span.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\NoDiscardFlowRules;
 *
 * $source = '<?php class Gateway { #[\NoDiscard] public static function charge(): bool'
 *     . ' { return true; } } function checkout(): void { Gateway::charge(); }';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $bag = new DiagnosticBag();
 *
 * NoDiscardFlowRules::check($ast, $bag);
 *
 * assert(count($bag->all()) === 1);
 * ```
 *
 * References: PHP NoDiscard and conservative interprocedural call graphs.
 *
 * @experimental
 */
final class NoDiscardFlowRules
{
    public static function check(BlockNode $unit, DiagnosticBag $bag): void
    {
        $lexical = LexicalContextIndex::fromBlock($unit);
        $graph = CallGraphBuilder::fromUnit(unit: $unit, inferReceivers: true);

        if ($lexical === null || $graph === null) {
            return;
        }

        $required = self::required($lexical);
        $reported = self::reported($bag);

        foreach ($graph->sites as $caller => $sites) {
            $body = $lexical->callables[$caller]->node->body();
            $discarded = $body instanceof BlockNode ? self::discarded($body) : [];

            foreach ($sites as $site) {
                self::report(site: $site, discarded: $discarded, required: $required, context: [$bag, $reported]);
            }
        }
    }

    /** @return array<string, true> */
    private static function required(LexicalContextIndex $lexical): array
    {
        $required = [];

        foreach ($lexical->callables as $key => $callable) {
            if (self::annotated($callable) && NoDiscardRules::violation($callable->node, new NoDiscardScope('')) === null) {
                $required[$key] = true;
            }
        }

        return $required;
    }

    private static function annotated(CallGraphCallable $callable): bool
    {
        $context = $callable->lexical;

        if ($context === null) {
            return false;
        }

        foreach ($callable->node->attributeGroups() as $group) {
            foreach ($group->attributes() as $attribute) {
                if ($context->nominal()->resolve($attribute->name()) === 'nodiscard') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, true> */
    private static function discarded(BlockNode $body): array
    {
        $graph = ControlFlowBuilder::build($body);

        if ($graph === null) {
            return [];
        }

        $sites = [];

        foreach ($graph->vertices as $node) {
            if ($node instanceof ExpressionStmtNode) {
                $sites[spl_object_id($node->expression())] = true;
            }
        }

        return $sites;
    }

    /** @return array<string, Diagnostic> the discarded-value warnings already reported, keyed by their offsets */
    private static function reported(DiagnosticBag $bag): array
    {
        $reported = [];

        foreach ($bag->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::DISCARDED_RETURN_VALUE) {
                $reported[$diagnostic->span->startOffset . ':' . $diagnostic->span->endOffset] = $diagnostic;
            }
        }

        return $reported;
    }

    /**
     * @param array<int, true> $discarded
     * @param array<string, true> $required
     * @param array{DiagnosticBag, array<string, Diagnostic>} $context
     */
    private static function report(CallGraphSite $site, array $discarded, array $required, array $context): void
    {
        $node = $site->node;
        [$bag, $reported] = $context;

        if (!isset($discarded[spl_object_id($node)]) || !self::ordinaryCall($node) || $site->isUnresolved()) {
            return;
        }

        foreach ($site->targets as $target) {
            if (!isset($required[$target])) {
                return;
            }
        }

        $span = $node->span();

        if (!isset($reported[$span->startOffset . ':' . $span->endOffset])) {
            $bag->warning(
                code: DiagnosticCode::DISCARDED_RETURN_VALUE,
                pass: PassKind::TypeCheck,
                message: 'The return value of ' . implode(' | ', $site->targets) . '() is expected to be consumed',
                span: $span,
            );
        }
    }

    private static function ordinaryCall(Node $node): bool
    {
        if (!$node instanceof Expr\MethodCallNode && !$node instanceof Expr\StaticCallNode && !$node instanceof Expr\FunctionCallNode) {
            return false;
        }

        foreach ($node->arguments() as $argument) {
            if ($argument instanceof Expr\VariadicPlaceholderNode) {
                return false;
            }
        }

        return !$node instanceof Expr\MethodCallNode || !$node->isNullSafe();
    }
}
