<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/batch-tree-consumer.php';

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;

// Only trusted, local worker output, never user-supplied serialized objects.
// Restrict the object graph to classes in the package's data namespaces.
$root = dirname(__DIR__, 2) . '/src';
$allowed = [DiagnosticBag::class];
foreach (['AST', 'ValueObject', 'Enum', 'Semantic'] as $namespace) {
    $directory = $root . '/' . $namespace;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $allowed[] = 'KaririCode\\Parser\\' . str_replace('/', '\\', $relative);
        }
    }
}
while (($line = fgets(STDIN, 24 * 1024 * 1024)) !== false) {
    $job = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($job['wire_bytes'] > 16 * 1024 * 1024) {
        throw new RuntimeException('Payload exceeds transport bound');
    }
    $wire = isset($job['wire']) ? base64_decode($job['wire'], true) : file_get_contents($job['wire_path']);
    if ($wire === false || strlen($wire) !== $job['wire_bytes'] || hash('sha256', $wire) !== $job['wire_hash']) {
        throw new RuntimeException('Corrupt payload');
    }
    $value = unserialize($wire, ['allowed_classes' => $allowed, 'max_depth' => 4096]);
    if (!is_array($value) || count($value) !== 2 || ($value[0] !== null && !$value[0] instanceof Node)
        || !$value[1] instanceof DiagnosticBag || serialize($value) !== $wire) {
        throw new RuntimeException('Failed exact object round trip');
    }
    [$ast, $bag] = $value;
    $digest = hash('sha256', serialize([$ast, $bag->all(), $bag->isTruncated()]));
    if ($digest !== $job['digest'] || ($ast !== null && $bag->errors() === []) !== $job['accepted']
        || $bag->isTruncated() !== $job['truncated']) {
        throw new RuntimeException('Reconstructed result mismatch');
    }
    if (isset($job['wire_path']) && !unlink($job['wire_path'])) {
        throw new RuntimeException('Spool cleanup failed');
    }
    echo json_encode(['id' => $job['id'], 'digest' => $digest, 'tree' => consumeTree($ast, $bag)], JSON_THROW_ON_ERROR), PHP_EOL;
    unset($value, $ast, $bag, $wire, $job);
}
