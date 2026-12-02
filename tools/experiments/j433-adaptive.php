<?php

declare(strict_types=1);

use KaririCode\Parser\AST\Node;

/** A batch shares one preorder traversal, without keeping an index. */
function j433Fused(?Node $root, array $requests): array
{
    $out = [];
    $routes = [];
    foreach ($requests as $i => [$kinds, $lo, $hi]) {
        $out[$i] = array_fill_keys($kinds, []);
        foreach (array_keys($out[$i]) as $kind) {
            $routes[$kind][] = [$i, $lo, $hi];
        }
    }
    $ordinal = 0;
    if ($root !== null) {
        j43Walk($root, 0, $ordinal, static function (Node $node, int $index, int $depth) use (&$out, $routes): void {
            $kind = $node->kind()->name;
            if (!isset($routes[$kind])) {
                return;
            }
            $start = $node->span()->start->offset;
            $row = null;
            foreach ($routes[$kind] as [$i, $lo, $hi]) {
                if ($start >= $lo && $start < $hi) {
                    $row ??= j43Row($node, $index, $depth);
                    $out[$i][$kind][] = $row;
                }
            }
        });
    }

    return $out;
}

/** Limit retained rows, not PHP heap bytes. Never publish a partial index. */
function j433Selective(?Node $root, array $kinds, int $cap): ?array
{
    $wanted = array_fill_keys($kinds, true);
    $buckets = [];
    $ordinal = $retained = 0;
    if ($root === null) {
        return $buckets;
    }
    try {
        j43Walk($root, 0, $ordinal, static function (Node $node, int $index, int $depth) use (&$buckets, &$retained, $wanted, $cap): void {
            $kind = $node->kind()->name;
            if (!isset($wanted[$kind])) {
                return;
            }
            if ($retained >= $cap) {
                throw new LengthException('Retained row cap');
            }
            $buckets[$kind][] = j43Row($node, $index, $depth);
            ++$retained;
        });
    } catch (LengthException) {
        return null;
    }

    return $buckets;
}

/** Known batches from one immutable parse result; no cross-file cache. */
function j433Consume(?Node $root, array $requests, string $mode, int $batchSize, int $cap = 4096, ?array &$stats = null): array
{
    if ($batchSize < 1 || $cap < 0) {
        throw new InvalidArgumentException('Invalid limits');
    }
    $stats = ['simple' => 0, 'fused' => 0, 'indexed' => 0, 'refused' => 0, 'retained' => 0];
    if ($requests === []) {
        return [];
    }
    if ($mode === 'reference' || $mode === 'array') {
        return j43Consume($root, $requests, $mode);
    }
    $batches = array_chunk($requests, $batchSize);
    if ($mode === 'adaptive' && count($requests) === 1) {
        ++$stats['simple'];

        return j43Consume($root, $requests, 'reference');
    }
    $index = null;
    // Batch plan is known in advance. Index only when multiple batches
    // remain, and only the kinds those batches will actually request.
    if ($mode === 'adaptive' && count($batches) >= 3) {
        $kinds = [];
        foreach ($requests as [$wanted]) {
            foreach ($wanted as $kind) {
                $kinds[$kind] = true;
            }
        }
        $index = j433Selective($root, array_keys($kinds), $cap);
        if ($index === null) {
            ++$stats['refused'];
        } else {
            $stats['retained'] = array_sum(array_map('count', $index));
        }
    }
    $out = [];
    foreach ($batches as $batch) {
        if ($index === null) {
            ++$stats['fused'];
            foreach (j433Fused($root, $batch) as $answer) {
                $out[] = $answer;
            }
        } else {
            ++$stats['indexed'];
            foreach ($batch as [$kinds, $lo, $hi]) {
                $out[] = j43Query($index, $kinds, $lo, $hi, false);
            }
        }
    }

    return $out;
}
