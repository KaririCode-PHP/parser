<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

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
    echo json_encode([
        'id' => $job['id'],
        'digest' => hash('sha256', $payload),
        'accepted' => !$result->hasErrors() && $result->ast !== null,
        'truncated' => $result->diagnostics->isTruncated(),
        'payload_bytes' => strlen($payload),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    unset($source, $result, $payload);
}
