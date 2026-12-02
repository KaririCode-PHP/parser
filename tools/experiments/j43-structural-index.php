<?php

declare(strict_types=1);

use KaririCode\Parser\AST\Node;

/**
 * Occurrences in children() preorder, not distinct object identities.
 * Rows: ordinal, depth, start byte, end byte, start line/column, end line/column.
 * Filter by start byte in [lo, hi), preserving occurrence order within kind.
 */
function j43Row(Node $node, int $ordinal, int $depth): array
{
    $span = $node->span();

    return [$ordinal, $depth, $span->start->offset, $span->end->offset,
        $span->start->line, $span->start->column, $span->end->line, $span->end->column];
}

function j43Walk(Node $node, int $depth, int &$ordinal, callable $visit): void
{
    $visit($node, $ordinal++, $depth);
    foreach ($node->children() as $child) {
        j43Walk($child, $depth + 1, $ordinal, $visit);
    }
}

function j43Reference(?Node $root, array $kinds, int $lo, int $hi): array
{
    $out = array_fill_keys($kinds, []);
    $ordinal = 0;
    if ($root !== null) {
        j43Walk($root, 0, $ordinal, static function (Node $node, int $index, int $depth) use (&$out, $lo, $hi): void {
            $kind = $node->kind()->name;
            if (isset($out[$kind])) {
                $start = $node->span()->start->offset;
                if ($start >= $lo && $start < $hi) {
                    $out[$kind][] = j43Row($node, $index, $depth);
                }
            }
        });
    }

    return $out;
}

/** Internal trusted snapshot; no decoder for externally supplied binary. */
function j43Build(?Node $root, bool $packed, int $cap = 32768): ?array
{
    $buckets = [];
    $ordinal = 0;
    if ($root === null) {
        return $buckets;
    }
    try {
        j43Walk($root, 0, $ordinal, static function (Node $node, int $index, int $depth) use (&$buckets, $packed, $cap): void {
            if ($index >= $cap) {
                throw new LengthException('Snapshot occurrence cap');
            }
            $kind = $node->kind()->name;
            $row = j43Row($node, $index, $depth);
            foreach ($row as $value) {
                if ($value < 0 || $value > 0xffffffff) {
                    throw new LengthException('Coordinate outside u32');
                }
            }
            if ($packed) {
                $buckets[$kind] = ($buckets[$kind] ?? '') . pack('V8', ...$row);
            } else {
                $buckets[$kind][] = $row;
            }
        });
    } catch (LengthException) {
        return null;
    }

    return $buckets;
}

function j43Query(array $buckets, array $kinds, int $lo, int $hi, bool $packed): array
{
    $out = array_fill_keys($kinds, []);
    foreach ($kinds as $kind) {
        if (!$packed) {
            foreach ($buckets[$kind] ?? [] as $row) {
                if ($row[2] >= $lo && $row[2] < $hi) {
                    $out[$kind][] = $row;
                }
            }
            continue;
        }
        $buffer = $buckets[$kind] ?? '';
        for ($offset = 0, $size = strlen($buffer); $offset < $size; $offset += 32) {
            // Only read the start coordinate when filtering; decode full row
            // for results, never create Token, Span, Position or Node objects.
            $start = unpack('Vstart', $buffer, $offset + 8)['start'];
            if ($start >= $lo && $start < $hi) {
                $out[$kind][] = array_values(unpack('V8', $buffer, $offset));
            }
        }
    }

    return $out;
}

function j43Requests(int $size, int $count): array
{
    $sets = [
        ['Function_', 'Method', 'Class_', 'Property'],
        ['Variable', 'FunctionCall', 'MethodCall', 'StaticCall'],
        ['Assign', 'Binary', 'Return_', 'Literal'],
        ['Name', 'Param', 'Attribute', 'Error'],
    ];
    $requests = [];
    for ($i = 0; $i < $count; ++$i) {
        $lo = $i < 4 ? 0 : intdiv($size * (($i * 7) % 11), 12);
        $hi = $i < 4 ? $size + 1 : min($size + 1, $lo + max(1, intdiv($size, 3)));
        $requests[] = [$sets[$i % 4], $lo, $hi];
    }

    return $requests;
}

function j43Consume(?Node $root, array $requests, string $mode, int $cap = 32768): array
{
    $out = [];
    $packed = $mode === 'packed';
    $index = $mode === 'reference' ? null : j43Build($root, $packed, $cap);
    foreach ($requests as [$kinds, $lo, $hi]) {
        $out[] = $index === null
            ? j43Reference($root, $kinds, $lo, $hi)
            : j43Query($index, $kinds, $lo, $hi, $packed);
    }

    return $out;
}
