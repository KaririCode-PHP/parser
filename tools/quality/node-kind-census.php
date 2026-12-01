<?php

declare(strict_types=1);

// Observed coverage, not a declaration that every enum case is reachable.
require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Enum\NodeKind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

$parser = new PhpParser();
$config = new ParseConfig(bind: false, typeCheck: false);
$counts = array_fill_keys(array_map(static fn(NodeKind $kind): string => $kind->name, NodeKind::cases()), 0);
$inputs = corpus($argv[1] ?? null);
$parsed = 0;
$rejected = 0;
$fixtures = [
    'control' => '<?php for ($i = 0; $i < 2; $i++) { if ($i) { break; } else { continue; } } do { echo 1; } while (false);',
    'exceptions' => '<?php try { throw new Exception(); } catch (Exception $e) { echo 1; } finally { echo 2; }',
    'declarations' => '<?php namespace A { interface I {} trait T {} enum E { case X; } class C implements I { use T; public const X = 1; public int $x { get => 1; } } }',
    'expressions' => '<?php $a = [1, 2]; $b = match ($a[0]) { 1 => 2, default => 0 }; $f = fn(int $n): int => $n + 1; $x = $obj?->f(); $y = $obj?->x;',
    'types' => '<?php function f((A&B)|null $x, ?C $y): void {}',
    'statements' => '<?php global $a; static $b = 1; unset($a); goto end; end: declare(ticks=1);',
    'strings' => '<?php echo "hello {$a[0]}";',
];
$fixtureCounts = [];
foreach ($fixtures as $name => $source) {
    $result = $parser->parse($source, $config);
    if ($result->hasErrors() || $result->ast === null) {
        throw new RuntimeException('NodeKind fixture rejected: ' . $name);
    }
    $stack = [$result->ast];
    $seen = [];
    while ($stack !== []) {
        $node = array_pop($stack);
        $kind = $node->kind()->name;
        ++$counts[$kind];
        $seen[$kind] = true;
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
    $fixtureCounts[$name] = array_keys($seen);
}

$recoveryCounts = [];
foreach (['<?php )', '<?php echo ;', '<?php $x = ;'] as $source) {
    $result = $parser->parse($source, $config);
    if (!$result->hasErrors()) {
        throw new RuntimeException('Malformed recovery fixture was accepted');
    }
    $stack = $result->ast === null ? [] : [$result->ast];
    while ($stack !== []) {
        $node = array_pop($stack);
        $kind = $node->kind()->name;
        ++$counts[$kind];
        $recoveryCounts[$kind] = ($recoveryCounts[$kind] ?? 0) + 1;
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
}
ksort($recoveryCounts);

foreach ($inputs as $file) {
    $result = $parser->parse((string) file_get_contents($file), $config);
    if ($result->hasErrors() || $result->ast === null) {
        ++$rejected;
        continue;
    }

    ++$parsed;
    $stack = [$result->ast];
    while ($stack !== []) {
        $node = array_pop($stack);
        ++$counts[$node->kind()->name];
        foreach ($node->children() as $child) {
            $stack[] = $child;
        }
    }
}

if ($parsed === 0) {
    throw new RuntimeException('Empty observed NodeKind corpus');
}

ksort($counts);
$unobserved = array_keys(array_filter($counts, static fn(int $count): bool => $count === 0));
echo json_encode([
    'enum_cases' => count($counts),
    'observed_cases' => count($counts) - count($unobserved),
    'parsed_files' => $parsed,
    'rejected_files' => $rejected,
    'counts' => $counts,
    'fixture_kinds' => $fixtureCounts,
    'recovery_counts' => $recoveryCounts,
    'unobserved' => $unobserved,
    'interpretation' => 'Unobserved cases require explicit fixtures or documented reachability analysis.',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
