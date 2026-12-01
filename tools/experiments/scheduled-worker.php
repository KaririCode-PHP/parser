<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/batch-tree-consumer.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
while (($line = fgets(STDIN)) !== false) {
    $job = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $source = file_get_contents($job['path']);
    if ($source === false || hash('sha256', $source) !== $job['source_hash']) {
        throw new RuntimeException('Input snapshot changed or unreadable');
    }
    $config = new ParseConfig(
        bind: $job['mode'] === 'semantic',
        typeCheck: $job['mode'] === 'semantic',
        limits: $job['limited'] ? new ResourceLimits(maxTokens: 8) : null,
        targetVersion: PhpVersion::Php86,
    );
    $result = $parser->parse($source, $config);
    $payload = serialize([$result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]);
    $response = [
        'id' => $job['id'],
        'digest' => hash('sha256', $payload),
        'accepted' => !$result->hasErrors() && $result->ast !== null,
        'truncated' => $result->diagnostics->isTruncated(),
        'payload_bytes' => strlen($payload),
    ];
    if ($job['transport'] === 'local') {
        $response['tree'] = consumeTree($result->ast, $result->diagnostics);
    } else {
        $wire = serialize([$result->ast, $result->diagnostics]);
        if (strlen($wire) > 16 * 1024 * 1024) {
            throw new RuntimeException('Payload exceeds transport bound');
        }
        $response['wire_bytes'] = strlen($wire);
        $response['wire_hash'] = hash('sha256', $wire);
        if ($job['transport'] === 'pipe') {
            $response['wire'] = base64_encode($wire);
        } elseif ($job['transport'] === 'spool') {
            $path = $job['spool'] . '/' . $job['id'] . '.ast';
            if (file_put_contents($path, $wire, LOCK_EX) !== strlen($wire)) {
                throw new RuntimeException('Incomplete spool write');
            }
            $response['wire_path'] = $path;
        } else {
            throw new RuntimeException('Unknown transport');
        }
        unset($wire);
    }
    echo json_encode($response, JSON_THROW_ON_ERROR), PHP_EOL;
    unset($source, $result, $payload, $response);
}
