<?php

declare(strict_types=1);

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;

/** Read-only full-tree consumer; no user code execution or retained AST. */
function consumeTree(?Node $ast, DiagnosticBag $bag): array
{
    $pending = $ast === null ? [] : [$ast];
    $kinds = [];
    $spanHash = hash_init('sha256');
    $count = 0;
    while ($pending !== []) {
        $node = array_pop($pending);
        $kind = $node->kind()->name;
        $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
        hash_update($spanHash, serialize([$kind, $node->span()]));
        ++$count;
        foreach (array_reverse($node->children()) as $child) {
            $pending[] = $child;
        }
    }
    ksort($kinds);

    return [
        'nodes' => $count,
        'kinds' => $kinds,
        'span_digest' => hash_final($spanHash),
        'diagnostic_count' => $bag->count(),
        'error_count' => $bag->errorCount(),
    ];
}
