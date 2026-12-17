<?php

declare(strict_types=1);

use KaririCode\Parser\Core\AST\Decl\ClassConstantNode;
use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\EnumCaseNode;
use KaririCode\Parser\Core\AST\Decl\EnumNode;
use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Decl\InterfaceNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Decl\TraitNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\ParseResult;
use KaririCode\Parser\ValueObject\Span;

/** File-local structural outline, not PHP name resolution or a project index. */
function outlineKind(Node $node): ?string
{
    return match (true) {
        $node instanceof NamespaceNode => 'namespace',
        $node instanceof ClassNode => 'class',
        $node instanceof InterfaceNode => 'interface',
        $node instanceof TraitNode => 'trait',
        $node instanceof EnumNode => 'enum',
        $node instanceof FunctionNode => 'function',
        $node instanceof MethodNode => 'method',
        $node instanceof PropertyNode => 'property',
        $node instanceof ClassConstantNode => 'class-constant',
        $node instanceof EnumCaseNode => 'enum-case',
        $node instanceof ParamNode && $node->isPromoted() => 'promoted-parameter',
        default => null,
    };
}

function outlineSpan(Span $span): array
{
    return [
        [$span->start->offset, $span->start->line, $span->start->column],
        [$span->end->offset, $span->end->line, $span->end->column],
    ];
}

/** Keep occurrence identity, even for duplicate or anonymous declarations. */
function outlineRecord(Node $node, array $parents): ?array
{
    $kind = outlineKind($node);
    if ($kind === null) {
        return null;
    }

    return ['kind' => $kind, 'name' => $node->name(), 'span' => outlineSpan($node->span()), 'parents' => $parents];
}

function childParents(?array $record, array $parents): array
{
    if ($record !== null && in_array($record['kind'], ['namespace', 'class', 'interface', 'trait', 'enum', 'function', 'method'], true)) {
        $parents[] = [$record['kind'], $record['name'], $record['span'][0][0]];
    }

    return $parents;
}

/** Reference: independent recursive outline traversal. */
function referenceOutline(Node $node, array $parents, array &$symbols): void
{
    $record = outlineRecord($node, $parents);
    if ($record !== null) {
        $symbols[] = $record;
    }
    $parents = childParents($record, $parents);
    foreach ($node->children() as $child) {
        referenceOutline($child, $parents, $symbols);
    }
}

/** Reference: independent recursive metrics traversal. */
function referenceMetrics(Node $node, int $depth, array &$metrics): void
{
    ++$metrics['nodes'];
    $metrics['max_depth'] = max($metrics['max_depth'], $depth);
    $kind = $node->kind()->name;
    $metrics['kinds'][$kind] = ($metrics['kinds'][$kind] ?? 0) + 1;
    foreach ($node->children() as $child) {
        referenceMetrics($child, $depth + 1, $metrics);
    }
}

function specializedConsumers(ParseResult $result, string $source, bool $fused): array
{
    $symbols = [];
    $metrics = ['nodes' => 0, 'max_depth' => 0, 'kinds' => []];
    if ($result->ast !== null) {
        if (!$fused) {
            referenceOutline($result->ast, [], $symbols);
            referenceMetrics($result->ast, 0, $metrics);
        } else {
            $pending = [[$result->ast, 0, []]];
            while ($pending !== []) {
                [$node, $depth, $parents] = array_pop($pending);
                ++$metrics['nodes'];
                $metrics['max_depth'] = max($metrics['max_depth'], $depth);
                $kind = $node->kind()->name;
                $metrics['kinds'][$kind] = ($metrics['kinds'][$kind] ?? 0) + 1;
                $record = outlineRecord($node, $parents);
                if ($record !== null) {
                    $symbols[] = $record;
                }
                $parents = childParents($record, $parents);
                foreach (array_reverse($node->children()) as $child) {
                    $pending[] = [$child, $depth + 1, $parents];
                }
            }
        }
    }
    ksort($metrics['kinds']);
    $bridge = new LspDiagnosticBridge();
    $diagnostics = [];
    foreach (PositionEncoding::cases() as $encoding) {
        $diagnostics[$encoding->name] = $bridge->toLsp($result->diagnostics, $source, $encoding);
    }

    return [
        'symbols' => $symbols,
        'metrics' => $metrics,
        'diagnostics' => $diagnostics,
        'truncated' => $result->diagnostics->isTruncated(),
    ];
}
