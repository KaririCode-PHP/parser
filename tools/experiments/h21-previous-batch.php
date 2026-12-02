<?php

declare(strict_types=1);

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\ValueObject\Position;

function referenceLsp(DiagnosticBag $bag, string $source): array
{
    $bridge = new LspDiagnosticBridge();
    $out = [];
    foreach (PositionEncoding::cases() as $encoding) {
        $out[$encoding->name] = $bridge->toLsp($bag, $source, $encoding);
    }

    return $out;
}

/** @return list<array{int,int,int,int}>|null sorted start/end/line/ordinal */
function lspQueries(DiagnosticBag $bag, string $source): ?array
{
    $size = strlen($source);
    if ($size > 1048576 || $bag->count() > 1024) {
        return null;
    }
    $starts = [0];
    $offset = -1;
    while (($offset = strpos($source, "\n", $offset + 1)) !== false) {
        $starts[] = $offset + 1;
    }
    $queries = [];
    foreach ($bag->all() as $d) {
        foreach ([$d->span->start, $d->span->end] as $p) {
            if ($p->line < 1 || $p->offset < 0 || $p->offset > $size || !isset($starts[$p->line - 1])) {
                return null;
            }
            $start = $starts[$p->line - 1];
            $end = $p->offset;
            if ($end < $start || $end > ($starts[$p->line] ?? $size)) {
                return null;
            }
            $queries[] = [$start, $end, $p->line - 1, count($queries)];
        }
    }
    sort($queries, SORT_REGULAR);

    return $queries;
}

function phpLspCounts(string $source, array $queries): array
{
    $start = -1;
    $pos = $cont = $lead = 0;
    $out = [];
    foreach ($queries as [$a, $b]) {
        if ($a !== $start) {
            $start = $pos = $a;
            $cont = $lead = 0;
        }
        $segment = substr($source, $pos, $b - $pos);
        $cont += (int) preg_match_all('/[\x80-\xBF]/', $segment);
        $lead += (int) preg_match_all('/[\xF0-\xF4]/', $segment);
        $out[] = [$b - $a, $b - $a - $cont + $lead, $b - $a - $cont];
        $pos = $b;
    }

    return $out;
}

/** Exact multi-encoding diagnostic contract. No native object or pointer escapes. */
function batchLsp(DiagnosticBag $bag, string $source, string $mode, bool $force = false): array
{
    if ($mode === 'reference' || (!$force && $bag->count() < 16) || $bag->count() === 0) {
        return referenceLsp($bag, $source);
    }
    $queries = lspQueries($bag, $source);
    if ($queries === null) {
        return referenceLsp($bag, $source);
    }
    $counts = phpLspCounts($source, $queries);
    $positions = [];
    foreach ($queries as $i => [$a, $b, $line, $ordinal]) {
        $positions[$ordinal] = [$line, $counts[$i]];
    }
    $out = [];
    foreach (PositionEncoding::cases() as $e => $encoding) {
        $records = [];
        foreach ($bag->all() as $i => $d) {
            [$lineA, $charsA] = $positions[2 * $i];
            [$lineB, $charsB] = $positions[2 * $i + 1];
            $records[] = [
                'range' => [
                    'start' => ['line' => $lineA, 'character' => $charsA[$e]],
                    'end' => ['line' => $lineB, 'character' => $charsB[$e]],
                ],
                'message' => $d->message,
                'severity' => match ($d->severity) {
                    Severity::Error => 1,
                    Severity::Warning => 2,
                    Severity::Info => 3,
                    Severity::Hint => 4,
                },
                'code' => $d->code,
                'source' => 'kariricode-parser',
            ];
        }
        $out[$encoding->name] = $records;
    }

    return $out;
}
