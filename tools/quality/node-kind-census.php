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
    'unobserved' => $unobserved,
    'interpretation' => 'Unobserved cases require explicit fixtures or documented reachability analysis.',
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
