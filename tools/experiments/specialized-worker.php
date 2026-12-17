<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require __DIR__ . '/specialized-consumers.php';

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
while (($line = fgets(STDIN)) !== false) {
    $job = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    // Explicit fault injection in this research-only worker.
    switch ($job['fault'] ?? '') {
        case 'crash':
            exit(73);
        case 'stall':
            usleep(3000000);
            break;
        case 'memory':
            $pressure = str_repeat('x', 160 * 1024 * 1024);
            unset($pressure);
            throw new RuntimeException('Memory fault unexpectedly survived');
        case 'protocol':
            echo "not-json\n";
            continue 2;
        case 'wrong-id':
            ++$job['id'];
            break;
    }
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
    $response['consumers'] = specializedConsumers($result, $source, $job['consumer'] === 'fused');
    $encoded = json_encode($response, JSON_THROW_ON_ERROR);
    if (strlen($encoded) > 1024 * 1024 - 1) {
        throw new RuntimeException('Specialized consumer response exceeds bound');
    }
    echo $encoded, PHP_EOL;
    unset($encoded);
    unset($source, $result, $payload, $response);
}
